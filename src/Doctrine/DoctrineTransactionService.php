<?php namespace services\utils;
/**
 * Copyright 2016 OpenStack Foundation
 * Licensed under the Apache License, Version 2.0 (the "License");
 * you may not use this file except in compliance with the License.
 * You may obtain a copy of the License at
 * http://www.apache.org/licenses/LICENSE-2.0
 * Unless required by applicable law or agreed to in writing, software
 * distributed under the License is distributed on an "AS IS" BASIS,
 * WITHOUT WARRANTIES OR CONDITIONS OF ANY KIND, either express or implied.
 * See the License for the specific language governing permissions and
 * limitations under the License.
 **/

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\ConnectionException;
use Doctrine\DBAL\Exception\ConnectionLost;
use Doctrine\DBAL\Exception\RetryableException;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events as OrmEvents;
use Doctrine\Persistence\ManagerRegistry;
use ErrorException;
use Exception;
use Illuminate\Support\Facades\Log;
use libs\utils\ITransactionService;

/**
 * Class DoctrineTransactionService
 * @package services\utils
 *
 * Root-aware transaction wrapper.
 *
 * Root (outermost) transaction:
 *  - owns the connection lifecycle (may retry on transient errors)
 *  - sets isolation level
 *  - flushes the EntityManager and issues the real COMMIT
 *  - on failure, rolls back and clears the EntityManager so no
 *    UnitOfWork state leaks into subsequent transactions
 *  - never retries once the real COMMIT has been attempted: a connection
 *    failure during COMMIT is ambiguous (the server may have already made
 *    the transaction durable), so re-executing the callback could duplicate
 *    every write and side effect; it surfaces as AmbiguousCommitException
 *    (driver exception preserved as previous) so callers - queue jobs
 *    especially - can fail without retrying instead of blind-retrying a
 *    retryable-looking driver exception
 *  - when the rollback itself fails (or a commit-phase failure is
 *    connection-level), the manager/connection pair is discarded and a
 *    fresh manager is reset into the registry, so direct registry
 *    consumers (which have no reconnect path of their own) never keep
 *    working against a dead handle
 *  - runs the closures registered through afterCommit() once the COMMIT
 *    succeeded, and drops them when the attempt fails
 *
 * Nested transaction (called while a DB transaction is already active):
 *  - uses Doctrine DBAL nesting counter (beginTransaction / commit)
 *  - flushes the EntityManager so auto-generated IDs are available
 *  - does NOT retry, reset the EntityManager, or close the connection
 *  - on error, rolls back only the nested level and re-throws,
 *    letting the root transaction decide how to handle the failure
 *
 * Savepoints are never enabled. Nested transactions are pure DBAL nesting-
 * counter bookkeeping (beginTransaction / commit / rollBack with no SQL at
 * nesting level > 1) - this is deliberate, not an oversight: Doctrine's
 * UnitOfWork is not savepoint-aware, so a savepoint rollback can silently
 * desynchronize the ORM's belief about what is persisted from what the
 * database actually holds. Without savepoints, DBAL's own isRollbackOnly
 * flag does the job instead: a nested rollBack() marks the shared connection
 * rollback-only (no SQL), and commit() at ANY level - nested, root, or even
 * Doctrine ORM's own internal per-flush() commit - checks that flag first
 * and fails immediately. A nested failure can therefore never be silently
 * absorbed into a successful root commit, even if an intermediate callback
 * catches it and continues; the whole business operation succeeds or fails
 * as one atomic unit.
 *
 * This relies on doctrine/dbal 3, where nesting without savepoints is the
 * default. doctrine/dbal 4 always nests with savepoints: a nested rollBack()
 * there rolls back to the savepoint and does NOT mark the connection
 * rollback-only, so the guarantee above does not hold on it.
 *
 * The root path re-checks that flag itself right before issuing the real
 * COMMIT: a rollback-only connection fails fast as a deterministic error
 * (DBAL would throw client-side before the COMMIT ever reaches the server),
 * so AmbiguousCommitException is reserved for failures of a COMMIT that was
 * actually sent to the server.
 *
 * Both paths also check that the transaction is still usable right before
 * they flush (failFastIfTransactionIsGone()), because commit() fails only
 * after the flush sent its statements. A deadlock is the case where that is
 * too late: MySQL has rolled the whole transaction back while DBAL still
 * counts it as open, so a flush made after a callback caught the deadlock
 * stores its rows at once, outside any transaction.
 */
final class DoctrineTransactionService implements ITransactionService
{
    const MaxRetries = 10;

    /**
     * @var ManagerRegistry
     */
    private $registry;

    /**
     * @var string
     */
    private $manager_name;

    /**
     * Closures registered through afterCommit while a transaction is active,
     * they run once the outermost transaction is committed.
     * @var Closure[]
     */
    private $after_commit_callbacks = [];

    /**
     * True while the callback of the outermost transaction() call is running, and during the flush
     * that follows it: the listeners of that flush can call transaction() and afterCommit() too.
     * The connection cannot answer that by itself: DBAL closes a lost connection and resets its
     * nesting level, so after a caught ConnectionLost it reports no transaction in the middle of one.
     * @var bool
     */
    private $root_callback_running = false;

    /**
     * DoctrineTransactionService constructor.
     * @param ManagerRegistry $registry the Doctrine registry of the application (laravel-doctrine binds it as
     *        ManagerRegistry::class)
     * @param string $manager_name name of the entity manager the transactions run on
     */
    public function __construct(ManagerRegistry $registry, string $manager_name)
    {
        $this->registry = $registry;
        $this->manager_name = $manager_name;
    }

    /**
     * @param Exception $e
     * @return bool
     */
    public function shouldReconnect(\Exception $e): bool
    {
        Log::debug
        (
            sprintf
            (
                "DoctrineTransactionService::shouldReconnect %s code %s message %s",
                get_class($e),
                $e->getCode(),
                $e->getMessage()
            )
        );
        if ($e instanceof RetryableException
            || $e instanceof ConnectionLost
            || $e instanceof ConnectionException
            || ($e instanceof ErrorException && str_contains($e->getMessage(), "Packets out of order"))) {
            return true;
        }
        if ($e instanceof \PDOException) {
            switch (intval($e->getCode())) {
                case 2006:
                    Log::warning("DoctrineTransactionService::shouldReconnect: MySQL server has gone away true");
                    return true;
                case 2002:
                    Log::warning("DoctrineTransactionService::shouldReconnect: php_network_getaddresses: getaddrinfo failed: nodename nor servname provided, or not known true");
                    return true;
            }
        }
        Log::debug
        (
            sprintf
            (
                "DoctrineTransactionService::shouldReconnect %s false",
                get_class($e),
            )
        );
        return false;
    }

    /**
     * @param Closure $callback
     * @param int|TransactionIsolationLevel $isolationLevel
     * @return mixed|null
     * @throws \Throwable
     */
    public function transaction(
        Closure $callback,
        int|TransactionIsolationLevel $isolationLevel = TransactionIsolationLevel::READ_COMMITTED
    )
    {
        $em   = $this->manager();
        $conn = $em->getConnection();

        // Both states are read exactly once so the routing decision cannot
        // disagree with itself.
        $emIsOpen = $em->isOpen();

        if ($conn->isTransactionActive()) {
            if ($emIsOpen) {
                return $this->runNestedTransaction($callback);
            }

            // A closed EM whose connection still holds an open transaction means a
            // nested failure was caught mid-propagation (the outer transaction()
            // frame has not unwound yet). Routing this into runNestedTransaction()
            // would hand the callback a dead EntityManager; routing it into
            // runRootTransaction() would be worse - resetManager() onto a BRAND-NEW
            // connection whose commits are durable even though the outer,
            // rollback-only transaction on the old connection rolls back: a
            // split-brain partial commit that escapes the atomicity guarantee
            // documented above. Refuse instead; the original nested failure must
            // propagate to the root.
            // Plain \RuntimeException intentionally - shouldReconnect() does not
            // match it, so this can never trigger the retry loop.
            throw new \RuntimeException(
                'DoctrineTransactionService::transaction the EntityManager was closed while its '
                . 'connection still has an active transaction (typically a nested failure that was '
                . 'caught and execution continued); refusing to start an independent root transaction '
                . 'whose writes would survive the outer rollback. Let the original failure propagate '
                . 'to the root transaction instead.'
            );
        }

        if ($this->root_callback_running) {
            // The outermost callback is still running but its connection holds no transaction:
            // the connection was lost mid-transaction and that failure was caught. A root started
            // here would commit on its own, on the new connection, while the writes made before
            // the loss are gone.
            throw $this->transactionLost('transaction');
        }

        return $this->runRootTransaction($callback, $isolationLevel);
    }

    /**
     * @inheritDoc
     *
     * A closure registered while the connection has an active transaction waits for the outermost
     * transaction() call to commit; it is dropped when that attempt fails (a retry runs the callback again,
     * which registers it again). Once the COMMIT succeeded the closures run in order; a closure that throws
     * is logged and does not fail the transaction, which is already committed.
     */
    public function afterCommit(Closure $callback): void
    {
        // root_callback_running: after a lost connection the connection reports no transaction, the
        // closure still belongs to the unfinished outermost one and is dropped with it
        if ($this->root_callback_running || $this->manager()->getConnection()->isTransactionActive()) {
            $this->after_commit_callbacks[] = $callback;
            return;
        }
        $callback();
    }

    /**
     * The connection lost the transaction the outermost call opened and the callback went on: DBAL
     * closed the connection after a ConnectionLost, or MySQL rolled the transaction back on a deadlock
     * (see failFastIfTransactionIsGone()). Nothing may be flushed from here on: the ORM would open and
     * commit a transaction of its own on the new connection, or store its rows outside any transaction
     * after the deadlock, a partial commit either way.
     * The exception is retryable: runRootTransaction() runs the whole unit of work again, as it does
     * for a ConnectionLost or a deadlock that was not caught. Any other exception thrown after the loss
     * is not retried and reaches the caller, with nothing flushed.
     */
    private function transactionLost(string $context): TransactionLostException
    {
        return new TransactionLostException(sprintf(
            'DoctrineTransactionService::%s the connection lost its transaction while the outermost '
            . 'transaction was still running (a connection failure or a deadlock was caught and execution '
            . 'continued); nothing was flushed and this attempt cannot be committed.',
            $context
        ));
    }

    /**
     * @return EntityManagerInterface
     */
    private function manager()
    {
        return $this->registry->getManager($this->manager_name);
    }

    /**
     * A nested/inner flush failure closes the EntityManager (ORM behavior); reaching
     * this point after a callback returns normally means it caught that error and
     * continued. Fail fast with the real cause instead of letting the flush below
     * die with an opaque EntityManagerClosed one or more nesting levels up from
     * where it actually happened.
     *
     * @param EntityManagerInterface $em
     * @param string $context
     * @throws \RuntimeException
     */
    private function failFastIfEntityManagerClosed($em, string $context): void
    {
        if (!$em->isOpen()) {
            // Plain \RuntimeException intentionally - shouldReconnect() does not
            // match it, so this can never trigger the retry loop.
            throw new \RuntimeException(sprintf(
                'DoctrineTransactionService::%s the EntityManager was closed during the callback '
                . '(typically a nested flush failure that was caught and execution continued); this '
                . 'transaction cannot be committed. Catching a failure from a nested transaction() '
                . 'call and continuing is never safe - the nested rollback already marked the '
                . 'connection rollback-only, so a commit at any level fails. Let the failure '
                . 'propagate to the root transaction instead.',
                $context
            ));
        }
    }

    /**
     * Runs right before a flush. A callback that caught a database failure and went on can get here with
     * no usable transaction, and the flush would then store its rows on their own:
     *  - a nested rollBack() marked the connection rollback-only. The commit after the flush would fail,
     *    but when a deadlock is what failed the nested call, the flush has stored its rows by then;
     *  - MySQL rolled the whole transaction back on a deadlock (1213), while DBAL still counts it as open.
     *    PDO learns that from the next successful statement, hence the DO 0 before asking it. This is
     *    retried like a lost connection: runRootTransaction() runs the whole unit of work again.
     * Only PDO MySQL is asked, at the cost of one DO 0 round trip per transaction() call, nested calls
     * included, and one more inside each flush: see addFlushGuard().
     * Not detected: a lock wait timeout (1205) that the callback caught. MySQL rolls back that statement
     * alone and keeps the transaction open, so the rest of the unit of work is flushed and committed.
     *
     * @param Connection $conn
     * @param string $context
     * @throws \RuntimeException
     */
    private function failFastIfTransactionIsGone($conn, string $context): void
    {
        if ($conn->isRollbackOnly()) {
            // Plain \RuntimeException intentionally - shouldReconnect() does not
            // match it, so this can never trigger the retry loop.
            throw new \RuntimeException(sprintf(
                'DoctrineTransactionService::%s the connection is marked rollback-only (a nested '
                . 'transaction rolled back and its failure was caught mid-chain); nothing was flushed. '
                . 'Let the original nested failure propagate to the root instead.',
                $context
            ));
        }

        $native = $conn->getNativeConnection();
        if (!$native instanceof \PDO || $native->getAttribute(\PDO::ATTR_DRIVER_NAME) !== 'mysql') return;

        $conn->executeStatement('DO 0');
        if (!$native->inTransaction()) {
            throw $this->transactionLost($context);
        }
    }

    /**
     * Rolls back the given connection if it still has an active transaction,
     * swallowing any rollback failure. Never lets a rollback failure replace the
     * callback's original exception: a reconnectable rollback error would
     * otherwise misclassify a business failure as retryable and re-execute
     * non-idempotent side effects.
     *
     * @param Connection $conn
     * @param \Throwable $cause
     * @param string $context
     * @return bool true when the connection is clean (rolled back, or nothing to
     *              roll back); false when the rollback attempt itself failed and
     *              the connection state is unknown (dead handle, possibly a stuck
     *              DBAL rollback-only flag - DBAL zeroes the nesting level before
     *              the physical rollback and only clears the flag after it succeeds)
     */
    private function safeRollback($conn, \Throwable $cause, string $context): bool
    {
        try {
            if ($conn->isTransactionActive()) {
                $conn->rollBack();
            }
            return true;
        } catch (\Throwable $rollbackError) {
            Log::warning(sprintf(
                "DoctrineTransactionService::%s rollback failed after '%s': %s",
                $context,
                $cause->getMessage(),
                $rollbackError->getMessage()
            ));
            return false;
        }
    }

    /**
     * Best-effort destructive cleanup for a manager/connection pair left in an
     * unknown or broken state (failed rollback, connection-level commit failure,
     * reconnectable error before retrying): closes the EntityManager, closes the
     * physical connection and swaps a fresh manager into the registry so
     * subsequent work on this process - including direct registry consumers
     * (repositories, serializers, queue jobs) reading OUTSIDE transaction(),
     * which have no reconnect/retry path of their own - gets a live pair instead
     * of a dead handle.
     *
     * Root-only: never call while an outer transaction still owns this
     * connection. Never throws - it must not mask the exception that led here.
     *
     * @param EntityManagerInterface $em
     */
    private function discardBrokenManager($em): void
    {
        try {
            if ($em->isOpen()) {
                $em->clear();
                $em->close();
            }
        } catch (\Throwable $ignore) {
        }

        try {
            $em->getConnection()->close();
        } catch (\Throwable $ignore) {
        }

        try {
            $this->registry->resetManager($this->manager_name);
        } catch (\Throwable $ignore) {
        }
    }

    /**
     * Post-failure registry hygiene for the root path. When the pair is known
     * to be broken (the rollback itself failed, or a commit-phase failure was
     * connection-level) it is discarded entirely; otherwise, if the EM was
     * closed (ORM behavior on any failed flush), a live manager is reset into
     * the registry so direct registry consumers (serializers, factories,
     * workers) don't hit EntityManagerClosed on their next operation.
     *
     * @param EntityManagerInterface $em
     * @param bool $pairIsBroken
     */
    private function restoreRegistryAfterFailure($em, bool $pairIsBroken): void
    {
        if ($pairIsBroken) {
            $this->discardBrokenManager($em);
            return;
        }

        if (!$em->isOpen()) {
            $this->registry->resetManager($this->manager_name);
        }
    }

    /**
     * Root (outermost) transaction: may retry on transient connection errors,
     * sets isolation level, flushes, and issues the real COMMIT.
     * Retries never happen once the real COMMIT has been attempted (ambiguous
     * outcome - see the class docblock).
     *
     * @param Closure $callback
     * @param int|TransactionIsolationLevel $isolationLevel
     * @return mixed|null
     * @throws \Throwable
     */
    private function runRootTransaction(Closure $callback, int|TransactionIsolationLevel $isolationLevel)
    {
        $retry = 0;

        while ($retry < self::MaxRetries) {
            $em = $this->manager();
            $commitStarted   = false;
            $rollbackFailed  = false;
            $transactionLost = false;

            try {
                if (!$em->isOpen()) {
                    Log::warning("DoctrineTransactionService::runRootTransaction: entity manager is closed, resetting...");
                    $em = $this->registry->resetManager($this->manager_name);
                }

                $conn = $em->getConnection();
                $conn->setTransactionIsolation($isolationLevel);

                try {
                    // Inside the try: DBAL advances its nesting level before the begin can fail (a
                    // dead connection, a listener that throws), and that level is rolled back below.
                    $conn->beginTransaction();
                    $this->root_callback_running = true;
                    $flushGuard = $this->addFlushGuard($em, $conn);
                    try {
                        $result = $callback($this);
                        // Before the closed manager check: a flush of the closure that failed on a
                        // lost connection closes the manager too, and that attempt is retried.
                        if ($conn->getTransactionNestingLevel() === 0) {
                            throw $this->transactionLost('runRootTransaction');
                        }
                        $this->failFastIfEntityManagerClosed($em, 'runRootTransaction');
                        $this->failFastIfTransactionIsGone($conn, 'runRootTransaction');
                        $em->flush();
                    } finally {
                        // off before the COMMIT: DBAL tells its commit listeners with no transaction open
                        $this->root_callback_running = false;
                        $em->getEventManager()->removeEventListener(OrmEvents::onFlush, $flushGuard);
                    }
                    // A rollback-only connection can never commit: DBAL throws
                    // ConnectionException::commitFailedRollbackOnly() client-side,
                    // BEFORE the COMMIT is ever sent to the server. The check before
                    // the flush found the connection clean, so reaching this point
                    // rollback-only means the flush marked it and still returned:
                    // one of its event listeners caught the failure of a nested
                    // transaction() call, and the ORM made no commit of its own
                    // afterwards (it makes none for an empty changeset, and
                    // postFlush runs after it) - a deterministic rollback, not an
                    // ambiguous commit. Fail with the real cause instead of letting
                    // the commit below be misclassified as ambiguous.
                    // Plain \RuntimeException intentionally - shouldReconnect()
                    // does not match it, so this can never trigger the retry loop.
                    if ($conn->isRollbackOnly()) {
                        throw new \RuntimeException(
                            'DoctrineTransactionService::runRootTransaction the connection is marked '
                            . 'rollback-only (a nested transaction rolled back and its failure was '
                            . 'caught mid-chain); this transaction was NOT committed and cannot be. '
                            . 'Let the original nested failure propagate to the root instead.'
                        );
                    }
                    // Anything past this point is the real COMMIT: a connection
                    // failure here is ambiguous (the server may have already made
                    // the transaction durable and only the ack was lost), so the
                    // retry path below must never re-execute the callback.
                    $commitStarted = true;
                    $conn->commit();
                } catch (\Throwable $inner) {
                    // the work of this attempt is discarded, so are its post commit actions
                    $this->after_commit_callbacks = [];
                    // Level 0 before the COMMIT was sent: the connection dropped the transaction this
                    // attempt opened. Cleanup only (the exception decides the retry): the pair is
                    // replaced even when the failure is not retried, because DBAL keeps the
                    // rollback-only flag of a connection it closed and the next transaction on it
                    // could not commit.
                    $transactionLost = !$commitStarted && $conn->getTransactionNestingLevel() === 0;
                    $rollbackFailed = !$this->safeRollback($conn, $inner, 'runRootTransaction');
                    // Root only: discard UnitOfWork state so pending persists/changesets
                    // from the failed callback cannot leak into the next transaction on
                    // this same EntityManager (phantom writes in catch-and-continue loops).
                    // A secondary clear() failure must never mask $inner.
                    try {
                        $em->clear();
                    } catch (\Throwable $ignore) {
                    }
                    throw $inner;
                }
            } catch (Exception $ex) {
                $retry++;

                if ($commitStarted) {
                    // The COMMIT itself failed after being sent to the server: its
                    // outcome is unknown, so retrying could duplicate every write
                    // and side effect of the callback. Propagate as a marker type -
                    // the raw driver exception (e.g. ConnectionLost) looks retryable
                    // to the layers above (Laravel queue tries, caller-side retries),
                    // which would re-execute the whole callback anyway; the marker is
                    // what lets them treat this as "operation state unknown" instead.
                    Log::error(sprintf(
                        "DoctrineTransactionService::runRootTransaction commit outcome unknown after '%s'; not retrying.",
                        $ex->getMessage()
                    ));
                    // A connection-level commit failure leaves a dead handle: discard
                    // the pair. Cleanup only - still never retry.
                    $this->restoreRegistryAfterFailure($em, $rollbackFailed || $this->shouldReconnect($ex));
                    throw new AmbiguousCommitException(
                        sprintf(
                            "DoctrineTransactionService::runRootTransaction commit outcome unknown after '%s'; "
                            . 'the transaction may or may not be durable - reconcile, do not blind-retry.',
                            $ex->getMessage()
                        ),
                        0,
                        $ex
                    );
                }

                if ($this->shouldReconnect($ex)) {
                    Log::warning(sprintf(
                        "DoctrineTransactionService::runRootTransaction reconnectable error '%s', retry %d/%d",
                        $ex->getMessage(),
                        $retry,
                        self::MaxRetries
                    ));

                    // Root only: destructive recovery is safe here because
                    // no outer transaction holds references to this EM/connection.
                    $this->discardBrokenManager($em);

                    if ($retry >= self::MaxRetries) {
                        Log::warning(sprintf("DoctrineTransactionService::runRootTransaction Max Retry Reached %d", $retry));
                        Log::error($ex);
                        throw $ex;
                    }

                    continue;
                }

                Log::warning("DoctrineTransactionService::runRootTransaction rolling back TX");
                Log::warning($ex);
                $this->restoreRegistryAfterFailure($em, $rollbackFailed || $transactionLost);
                throw $ex;
            } catch (\Throwable $throwable) {
                // \Error throwables (TypeError, etc.) are not \Exception and skip the
                // reconnect handling above, which typehints shouldReconnect(\Exception).
                // They are never retried, but a callback that closed the EM before
                // throwing one must still leave a live manager in the registry.
                $this->restoreRegistryAfterFailure($em, $rollbackFailed || $transactionLost);
                throw $throwable;
            }

            // committed: outside the try blocks above, so a post commit action can never
            // roll back or retry the transaction that produced it
            $this->runAfterCommitCallbacks();
            return $result;
        }

        throw new \RuntimeException("DoctrineTransactionService::runRootTransaction exceeded max retries.");
    }

    /**
     * Nested transaction: runs inside an already-active transaction.
     * Flushes so auto-generated IDs are available to the caller,
     * but does NOT retry, close the connection, or reset the EntityManager.
     * On failure, rolls back the nested level and re-throws to the root.
     *
     * @param Closure $callback
     * @return mixed|null
     * @throws \Throwable
     */
    private function runNestedTransaction(Closure $callback)
    {
        $em   = $this->manager();
        $conn = $em->getConnection();

        try {
            // inside the try, as in runRootTransaction(): a begin that fails has already opened its level
            $conn->beginTransaction();
            $result = $callback($this);
            if ($conn->getTransactionNestingLevel() === 0) {
                throw $this->transactionLost('runNestedTransaction');
            }
            $this->failFastIfEntityManagerClosed($em, 'runNestedTransaction');
            $this->failFastIfTransactionIsGone($conn, 'runNestedTransaction');
            $em->flush();
            $conn->commit();
            return $result;
        } catch (\Throwable $ex) {
            $this->safeRollback($conn, $ex, 'runNestedTransaction');
            // No resetManager, no close(), no retry - let the root handle recovery.
            throw $ex;
        }
    }

    /**
     * Runs the pending post commit actions, only when the outermost transaction is over.
     * The data is already committed at this point, so a failure here is logged and does not
     * fail (nor retry) the transaction that produced it.
     */
    private function runAfterCommitCallbacks(): void
    {
        if (count($this->after_commit_callbacks) === 0) return;
        if ($this->manager()->getConnection()->isTransactionActive()) return;

        while (count($this->after_commit_callbacks) > 0) {
            // detach the committed batch first: a callback that runs a transaction of its own and fails
            // clears the shared queue, that must not discard the callbacks of this batch that are still pending
            $batch = $this->after_commit_callbacks;
            $this->after_commit_callbacks = [];
            foreach ($batch as $callback) {
                try {
                    $callback();
                } catch (\Throwable $ex) {
                    Log::error($ex);
                }
            }
        }
    }

    /**
     * Registers an onFlush listener that stops a flush when the connection lost the transaction of
     * this attempt, so the whole unit of work is retried. It runs after the listeners the application
     * registered before the attempt: one of them that swallowed the failure of a lost connection would
     * otherwise let the ORM open and commit a transaction of its own on the new connection, with the
     * pending entities alone. It watches every flush of the attempt, those the closure calls included.
     * It asks failFastIfTransactionIsGone() as well, for a deadlock that one of those listeners swallowed,
     * or that the closure caught before a flush of its own: MySQL rolled the transaction back, DBAL still
     * counts it as open, and the flush would store its rows at once. The check the service makes before
     * its own flush sees neither: the listeners run after it, and it does not run before a flush of the
     * closure.
     *
     * @return object the listener, removed when the flush of the attempt is over
     */
    private function addFlushGuard($em, $conn): object
    {
        $guard = new class(function () use ($conn) {
            if ($conn->getTransactionNestingLevel() === 0) {
                throw $this->transactionLost('onFlush');
            }
            $this->failFastIfTransactionIsGone($conn, 'onFlush');
        }) {
            private $check;

            public function __construct(Closure $check)
            {
                $this->check = $check;
            }

            public function onFlush($args): void
            {
                ($this->check)();
            }
        };
        $em->getEventManager()->addEventListener(OrmEvents::onFlush, $guard);

        return $guard;
    }
}

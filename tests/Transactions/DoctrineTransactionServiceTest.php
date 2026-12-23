<?php namespace Tests\Transactions;
/**
 * Copyright 2026 OpenStack Foundation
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
use Doctrine\DBAL\ConnectionException;
use Doctrine\DBAL\Exception\CommitFailedRollbackOnly;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Mockery;
use Tests\TestCase;
use services\utils\AmbiguousCommitException;
use services\utils\DoctrineTransactionService;
use services\utils\TransactionLostException;

/**
 * Unit tests for DoctrineTransactionService root-vs-nested transaction behavior.
 *
 * Covers:
 * - Root transaction: retry on connection errors, flush, commit, EM reset
 * - Nested transaction: no retry, no EM reset, no connection close, flush, exception propagation
 * - Direct nesting: inner transaction() called inside outer transaction() (e.g. email-send pattern)
 * - Indirect nesting: service method with its own transaction() called from within another transaction()
 * - Connection error in nested: no destructive recovery, exception propagates to root
 * - Check before the flush: a rollback-only connection, a transaction MySQL rolled back (a caught deadlock)
 */
class DoctrineTransactionServiceTest extends TestCase
{
    private ManagerRegistry $registry;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function service(): DoctrineTransactionService
    {
        return new DoctrineTransactionService($this->registry, 'default');
    }

    /**
     * DBAL's client-side rollback-only commit error, of the installed doctrine/dbal version.
     */
    private static function commitFailedRollbackOnly(): \Throwable
    {
        return class_exists(CommitFailedRollbackOnly::class)
            ? CommitFailedRollbackOnly::new()
            : ConnectionException::commitFailedRollbackOnly();
    }

    /**
     * A native connection that is not PDO MySQL, what the connection mocks answer with by default: the check
     * before the flush sends it no statement.
     */
    private static function notPdoMySQL(): object
    {
        return new \stdClass();
    }

    /**
     * The native connection of a PDO driver.
     *
     * @return \PDO&\Mockery\MockInterface
     */
    private static function pdo(string $driver_name): \PDO
    {
        $pdo = Mockery::mock(\PDO::class);
        $pdo->shouldReceive('getAttribute')->with(\PDO::ATTR_DRIVER_NAME)->andReturn($driver_name);
        return $pdo;
    }

    // ─────────────────────────────────────────────────────────────────────────
    // Helpers
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Build mocked EM + Connection and the registry the service is built with.
     *
     * @param bool $transactionActive  Initial state of isTransactionActive()
     * @return array{EntityManagerInterface&\Mockery\MockInterface, Connection&\Mockery\MockInterface, ManagerRegistry&\Mockery\MockInterface}
     */
    private function buildMocks(bool $transactionActive = false): array
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isTransactionActive')->andReturn($transactionActive)->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em)->byDefault();

        $this->registry = $registry;

        return [$em, $conn, $registry];
    }

    // ─────────────────────────────────────────────────────────────────────────
    // ROOT TRANSACTION TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function testRootTransactionCommitsAndFlushes(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('setTransactionIsolation')
            ->once()
            ->with(TransactionIsolationLevel::READ_COMMITTED);
        $conn->shouldReceive('beginTransaction')->once();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $service = $this->service();
        $result = $service->transaction(function () {
            return 'success';
        });

        $this->assertSame('success', $result);
    }

    /**
     * DBAL savepoints are never enabled: nested transactions rely entirely on
     * DBAL's native isRollbackOnly propagation (rollBack() at nesting level > 1
     * without savepoints just marks the connection + decrements the counter;
     * commit() at ANY level checks isRollbackOnly first) instead of savepoints,
     * which desynchronize Doctrine's UnitOfWork from the database.
     */
    public function testRootTransactionNeverEnablesSavepoints(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('setNestTransactionsWithSavepoints')->never();
        $conn->shouldReceive('setTransactionIsolation')
            ->once()
            ->with(TransactionIsolationLevel::READ_COMMITTED);
        $conn->shouldReceive('beginTransaction')->once();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $service = $this->service();
        $result = $service->transaction(function () {
            return 'success';
        });

        $this->assertSame('success', $result);
    }

    public function testRootTransactionRollsBackOnNonRetryableException(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('beginTransaction')->once();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        // (a blanket `true` here would silently reroute this test to the nested path)
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('rollBack')->once();
        $conn->shouldReceive('commit')->never();
        $em->shouldReceive('flush')->never();

        $service = $this->service();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('business error');

        $service->transaction(function () {
            throw new \RuntimeException('business error');
        });
    }

    public function testRootTransactionRetriesOnConnectionLost(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        // First call: isTransactionActive returns false (root detection)
        // then returns true inside the inner catch for rollback check
        $txActiveSequence = [false, true, false];
        $txActiveIndex = 0;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(
            function () use (&$txActiveSequence, &$txActiveIndex) {
                $val = $txActiveSequence[$txActiveIndex] ?? false;
                $txActiveIndex++;
                return $val;
            }
        );

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em);

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();
        $result = $service->transaction(function () use (&$callCount) {
            $callCount++;
            if ($callCount === 1) {
                throw new TestRetryableException('Connection lost');
            }
            return 'recovered';
        });

        $this->assertSame('recovered', $result);
        $this->assertSame(2, $callCount, 'Callback should be retried after connection lost');
    }

    public function testRootTransactionResetsManagerOnConnectionError(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true, false);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->atLeast()->once(); // destructive recovery (also cleared by the root inner catch)
        $em->shouldReceive('close')->once(); // destructive recovery

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();
        $service->transaction(function () use (&$callCount) {
            $callCount++;
            if ($callCount === 1) {
                throw new TestRetryableException('gone');
            }
            return 'ok';
        });

        $this->assertSame(2, $callCount);
    }

    /**
     * transaction()'s root-vs-nested routing must not trust conn->isTransactionActive()
     * alone: a closed EntityManager while its connection still reports an active
     * transaction means a nested failure was caught mid-propagation (the outer
     * transaction() frame has not unwound yet). Routing that state into
     * runNestedTransaction() would hand the callback a dead EntityManager, and
     * routing it into runRootTransaction() would be worse: resetManager() builds a
     * brand-new EntityManager AND a brand-new DBAL connection, so the "recovered"
     * root would commit durable writes on the fresh connection while the outer,
     * rollback-only transaction on the old connection rolls back - a split-brain
     * partial commit. The only safe move is to refuse and let the original nested
     * failure propagate to the root.
     */
    public function testTransactionRefusesWhenEntityManagerClosedWithActiveTransaction(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isTransactionActive')->andReturn(true);
        $conn->shouldReceive('beginTransaction')->never();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(false); // closed

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->never();

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                return 'must-never-run';
            });
            $this->fail('Expected refusal when the EM is closed while a transaction is still active');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('refusing to start an independent root transaction', $e->getMessage());
            $this->assertSame(0, $callCount, 'Callback must never execute in this state');
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // NESTED TRANSACTION TESTS
    // ─────────────────────────────────────────────────────────────────────────

    public function testNestedTransactionFlushesAndCommits(): void
    {
        // Connection already has an active transaction → detected as nested
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $conn->shouldReceive('beginTransaction')->once();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();
        // Must NOT set isolation level in nested mode
        $conn->shouldReceive('setTransactionIsolation')->never();

        $service = $this->service();
        $result = $service->transaction(function () {
            return 'nested-result';
        });

        $this->assertSame('nested-result', $result);
    }

    /**
     * Nested transactions never inspect the connection's savepoint flag - the
     * savepoints-disabled warning mechanism (Finding 2) is removed entirely,
     * since nested no longer relies on savepoints at all.
     */
    public function testNestedTransactionNeverQueriesSavepointsFlag(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $conn->shouldReceive('getNestTransactionsWithSavepoints')->never();
        $conn->shouldReceive('beginTransaction')->once();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $service = $this->service();
        $result = $service->transaction(function () {
            return 'nested-result';
        });

        $this->assertSame('nested-result', $result);
    }

    public function testNestedTransactionDoesNotRetryOnConnectionError(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $conn->shouldReceive('isTransactionActive')->andReturn(true);
        $conn->shouldReceive('rollBack')->once();

        // Must NOT reset manager or close connection in nested
        $registry = $this->registry;
        $registry->shouldReceive('resetManager')->never();
        $conn->shouldReceive('close')->never();
        $em->shouldReceive('close')->never();
        $em->shouldReceive('clear')->never();

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                throw new TestRetryableException('inner connection lost');
            });
            $this->fail('Expected exception was not thrown');
        } catch (TestRetryableException $e) {
            // expected
        }

        $this->assertSame(1, $callCount, 'Nested transaction must NOT retry');
    }

    public function testNestedTransactionRollsBackAndRethrowsOnError(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $conn->shouldReceive('isTransactionActive')->andReturn(true);
        $conn->shouldReceive('rollBack')->once();
        $conn->shouldReceive('commit')->never();
        $em->shouldReceive('flush')->never(); // flush not reached on error
        $em->shouldReceive('clear')->never(); // nested must never discard the outer's in-flight UoW state

        $service = $this->service();

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('inner failure');

        $service->transaction(function () {
            throw new \LogicException('inner failure');
        });
    }

    /**
     * Mirrors testRootTransactionFailsFastWhenCallbackClosedEntityManager for
     * the nested path (finding #9): with 2+ levels of nesting, a deeper
     * nested flush failure closes the EntityManager; if a middle callback
     * catches that and continues, THIS nested transaction must also fail
     * fast with a clear error - not proceed to flush() and surface an
     * opaque EntityManagerClosed one level higher than before.
     *
     * isOpen() sequence: true (transaction() routing sees the still-open EM,
     * so this call runs as NESTED), then false (the deeper flush failure has
     * closed the EM by the time the post-callback guard runs).
     */
    public function testNestedTransactionFailsFastWhenDeeperNestedFlushClosedEntityManager(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $em->shouldReceive('isOpen')->andReturn(true, false);
        $conn->shouldReceive('isTransactionActive')->andReturn(true);
        $conn->shouldReceive('rollBack')->once();
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        $service = $this->service();

        try {
            $service->transaction(function () {
                return 'swallowed-deeper-failure';
            });
            $this->fail('Expected fail-fast RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('EntityManager was closed', $e->getMessage());
        }
    }

    // ─────────────────────────────────────────────────────────────────────────
    // DIRECT NESTING: inner transaction() inside outer transaction()
    // Simulates the email-send pattern (SummitPromoCodeService, etc.)
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Simulates the pattern at SummitPromoCodeService.php:980-998,
     * SummitRSVPInvitationService.php:448-458, etc.
     *
     * Outer transaction starts (root), inner transaction is called from within
     * the outer's closure. Inner must detect the active transaction and run
     * as nested (no retry, no EM reset).
     */
    public function testDirectNestingInnerRunsAsNested(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->once(); // only root sets isolation
        $conn->shouldReceive('close')->byDefault();

        // Track transaction active state: false initially (root detection),
        // then true once beginTransaction is called (for nested detection)
        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->andReturnUsing(function () use (&$txActive) {
            // Only outer commit sets txActive to false
            // In real Doctrine this decrements a counter, simulate with simple bool
        });
        $conn->shouldReceive('rollBack')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em)->byDefault();

        $this->registry = $registry;

        $service = $this->service();

        $innerExecuted = false;
        $result = $service->transaction(function ($tx) use ($service, &$innerExecuted) {
            // Simulates the inner transaction (e.g. getByIdExclusiveLock pattern)
            $innerResult = $service->transaction(function () use (&$innerExecuted) {
                $innerExecuted = true;
                return 'promo_code_entity';
            });

            // Outer continues with the result (e.g. dispatches email)
            return "dispatched:{$innerResult}";
        });

        $this->assertTrue($innerExecuted);
        $this->assertSame('dispatched:promo_code_entity', $result);
    }

    /**
     * Direct nesting: inner transaction throws — exception propagates to outer,
     * outer catches and the root handles the full rollback.
     * No EM reset or connection close happens during inner failure.
     *
     * This test verifies structural invariants only (no EM reset, no
     * connection close). It does NOT verify that this outer-catches-and-
     * continues pattern is safe: on a real DBAL connection, the inner
     * rollBack() sets isRollbackOnly=true, so the root's eventual commit()
     * would throw ConnectionException::commitFailedRollbackOnly (or the
     * ORM's OptimisticLockException wrapping it) instead of silently
     * succeeding - this mock does not model isRollbackOnly, so it cannot
     * assert that. DoctrineTransactionServiceDatabaseTest proves it on a real database.
     */
    public function testDirectNestingInnerErrorPropagatesWithoutDestroyingEM(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('close')->never(); // inner must NOT close connection

        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->never(); // inner must NOT clear EM
        $em->shouldReceive('close')->never(); // inner must NOT close EM

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->never(); // inner must NOT reset

        $this->registry = $registry;

        $service = $this->service();

        $outerCaughtException = null;
        $result = $service->transaction(function () use ($service, &$outerCaughtException) {
            try {
                $service->transaction(function () {
                    throw new \RuntimeException('lock acquisition failed');
                });
            } catch (\RuntimeException $e) {
                $outerCaughtException = $e;
                // Outer catches and continues (e.g. skips email dispatch)
                return 'skipped';
            }
        });

        $this->assertNotNull($outerCaughtException);
        $this->assertSame('lock acquisition failed', $outerCaughtException->getMessage());
        $this->assertSame('skipped', $result);
    }

    /**
     * Direct nesting with connection error in inner: inner must NOT retry
     * and must NOT do destructive recovery. Exception propagates to root
     * which then handles the reconnect logic.
     *
     * This is the exact scenario that was broken in the old code:
     * inner connection error would close/reset EM, destroying the outer TX.
     */
    public function testDirectNestingConnectionErrorInInnerDoesNotDestroyOuterTx(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->byDefault();

        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        // resetManager will be called by the ROOT's retry, not by the nested tx
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em)->byDefault();

        $this->registry = $registry;

        $service = $this->service();

        $outerCallCount = 0;
        $innerCallCount = 0;

        // The outer root transaction should catch the ConnectionLost from the inner,
        // and since it propagates through the root's inner try/catch,
        // the root will retry with reconnection.
        $result = $service->transaction(function () use ($service, &$outerCallCount, &$innerCallCount) {
            $outerCallCount++;
            if ($outerCallCount === 1) {
                // First outer attempt: inner throws connection error
                $service->transaction(function () use (&$innerCallCount) {
                    $innerCallCount++;
                    throw new TestRetryableException('packets out of order');
                });
            }
            // Second outer attempt (after retry): succeeds
            return 'recovered';
        });

        $this->assertSame('recovered', $result);
        $this->assertSame(2, $outerCallCount, 'Root should retry after inner connection error');
        $this->assertSame(1, $innerCallCount, 'Inner must NOT retry — only called once');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // INDIRECT NESTING: service method that opens its own transaction
    // called from within another transaction
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Simulates SummitOrderService.php:2287 calling CompanyService::addCompany()
     * from within its own transaction. addCompany() opens its own transaction()
     * which should run as nested.
     */
    public function testIndirectNestingServiceCallRunsAsNested(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->once(); // only root
        $conn->shouldReceive('close')->byDefault();

        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em)->byDefault();

        $this->registry = $registry;

        $service = $this->service();

        // Simulate CompanyService::addCompany() — has its own transaction() call
        $addCompany = function () use ($service) {
            return $service->transaction(function () {
                // Simulates: CompanyFactory::build + repository->add + return company
                return (object)['id' => 99, 'name' => 'Test Corp'];
            });
        };

        // Simulate SummitOrderService outer transaction calling addCompany
        $result = $service->transaction(function () use ($addCompany) {
            $company = $addCompany();
            // Caller uses the result (attendee->setCompany)
            return "assigned:{$company->name}";
        });

        $this->assertSame('assigned:Test Corp', $result);
    }

    /**
     * Simulates SummitService.php:3079 calling SpeakerService::addSpeaker()
     * from within a transaction. The inner addSpeaker() transaction flushes
     * (so IDs are available) but doesn't retry or reset EM.
     */
    public function testIndirectNestingInnerFlushGeneratesIds(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();

        // Track flush calls — both root and nested should flush
        $flushCount = 0;
        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->andReturnUsing(function () use (&$flushCount) {
            $flushCount++;
        });
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em)->byDefault();

        $this->registry = $registry;

        $service = $this->service();

        // Simulate SpeakerService::addSpeaker — its own transaction
        $addSpeaker = function (array $data) use ($service) {
            return $service->transaction(function () use ($data) {
                // After flush, auto-increment ID would be available
                return (object)['id' => 42, 'email' => $data['email']];
            });
        };

        $result = $service->transaction(function () use ($addSpeaker) {
            $speaker = $addSpeaker(['email' => 'speaker@example.com']);
            // Caller uses speaker ID immediately
            return "speaker_id:{$speaker->id}";
        });

        $this->assertSame('speaker_id:42', $result);
        // Nested flush (addSpeaker) + root flush = 2 total
        $this->assertSame(2, $flushCount, 'Both nested and root should flush');
    }

    /**
     * Simulates SponsorUserSyncService.php:171 calling
     * SummitSponsorService::addSponsorUser() which fails.
     * The inner error propagates to the outer without destroying EM.
     */
    public function testIndirectNestingInnerServiceErrorDoesNotDestroyOuter(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->never(); // critical: must NOT reset

        $this->registry = $registry;

        $service = $this->service();

        // Simulate addSponsorUser that throws validation error
        $addSponsorUser = function () use ($service) {
            return $service->transaction(function () {
                throw new \InvalidArgumentException('Sponsor not found.');
            });
        };

        // Outer transaction catches the inner failure and handles gracefully
        $result = $service->transaction(function () use ($addSponsorUser) {
            try {
                $addSponsorUser();
            } catch (\InvalidArgumentException $e) {
                return "handled:{$e->getMessage()}";
            }
            return 'unreachable';
        });

        $this->assertSame('handled:Sponsor not found.', $result);
    }

    /**
     * Simulates ScheduleService.php:510 calling SummitService::publishEvent()
     * from within a transaction. publishEvent() has its own transaction that
     * runs as nested — verifies the full happy-path flow with multiple
     * indirect nested calls in sequence.
     */
    public function testIndirectNestingMultipleNestedCallsInSequence(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('setTransactionIsolation')->once(); // only root
        $conn->shouldReceive('close')->byDefault();

        $txActive = false;
        $conn->shouldReceive('isTransactionActive')->andReturnUsing(function () use (&$txActive) {
            return $txActive;
        });
        $conn->shouldReceive('beginTransaction')->andReturnUsing(function () use (&$txActive) {
            $txActive = true;
        });
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->never();

        $this->registry = $registry;

        $service = $this->service();

        // Simulate multiple service calls (TagService::addTag, SpeakerService::addSpeaker)
        $addTag = function (string $name) use ($service) {
            return $service->transaction(function () use ($name) {
                return (object)['id' => rand(1, 100), 'tag' => $name];
            });
        };

        $addSpeaker = function (string $email) use ($service) {
            return $service->transaction(function () use ($email) {
                return (object)['id' => rand(1, 100), 'email' => $email];
            });
        };

        $publishEvent = function () use ($service) {
            return $service->transaction(function () {
                return 'published';
            });
        };

        // Outer transaction makes multiple service calls (simulates SummitSubmissionInvitationService)
        $result = $service->transaction(function () use ($addTag, $addSpeaker, $publishEvent) {
            $tag1 = $addTag('cloud');
            $tag2 = $addTag('kubernetes');
            $speaker = $addSpeaker('speaker@test.org');
            $status = $publishEvent();
            return "{$tag1->tag},{$tag2->tag},{$speaker->email},{$status}";
        });

        $this->assertSame('cloud,kubernetes,speaker@test.org,published', $result);
    }

    // ─────────────────────────────────────────────────────────────────────────
    // EDGE CASES
    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Root transaction exhausts max retries on persistent connection errors.
     */
    public function testRootTransactionThrowsAfterMaxRetries(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->byDefault();
        $conn->shouldReceive('commit')->never();
        $conn->shouldReceive('rollBack')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->never();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->andReturn($em)->byDefault();

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                throw new TestRetryableException('persistent failure');
            });
            $this->fail('Expected retryable exception was not thrown');
        } catch (TestRetryableException $e) {
            // Should have been called MaxRetries times
            $this->assertSame(DoctrineTransactionService::MaxRetries, $callCount);
        }
    }

    /**
     * A connection failure during the root COMMIT itself is ambiguous: the server
     * may have already made the transaction durable even though the client never
     * received the acknowledgment (ack-lost scenario). Retrying would re-execute
     * the whole callback and duplicate every write and side effect (orders,
     * tickets, emails), so commit-phase failures must bypass the reconnect/retry
     * path and propagate immediately.
     *
     * Because the failure is connection-level, the dead physical handle must not
     * stay registered either: the manager/connection pair is discarded (closed +
     * resetManager) so subsequent work on this worker - including direct Registry
     * reads outside transaction() - gets a live pair. Cleanup only: still no retry.
     *
     * The failure surfaces as AmbiguousCommitException (original as previous):
     * the in-service guard alone can't stop the layer above (Laravel queue
     * tries, caller-side retries) from re-executing the whole callback on a
     * retryable-looking driver exception - the marker type is what lets a job
     * handler fail() without retry. It must never match shouldReconnect().
     */
    public function testRootTransactionDoesNotRetryWhenCommitFails(): void
    {
        [$em, $conn, $registry] = $this->buildMocks(transactionActive: false);

        // DBAL decrements the nesting level in a finally block even when the
        // physical COMMIT fails, so by the time the exception is caught no
        // transaction is active - buildMocks' byDefault(false) models this.
        $original = new TestRetryableException('server has gone away during COMMIT');
        $conn->shouldReceive('commit')
            ->once()
            ->andThrow($original);
        $conn->shouldReceive('rollBack')->never();
        $conn->shouldReceive('close')->once();

        $em->shouldReceive('close')->once();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                return 'ok';
            });
            $this->fail('Expected the commit-phase failure to propagate');
        } catch (AmbiguousCommitException $e) {
            $this->assertSame(1, $callCount, 'Callback must not be re-executed after an ambiguous commit failure');
            $this->assertSame($original, $e->getPrevious(), 'The driver exception must be preserved as previous');
            $this->assertStringContainsString('commit outcome unknown', $e->getMessage());
            $this->assertFalse($service->shouldReconnect($e), 'The marker type must never classify as retryable');
        }
    }

    /**
     * The commit-phase ambiguity guard must not swallow DETERMINISTIC client-side
     * commit failures. DBAL's Connection::commit() checks its rollback-only flag
     * FIRST and throws its rollback-only error (ConnectionException::commitFailedRollbackOnly()
     * on doctrine/dbal 3, CommitFailedRollbackOnly on 4) before the
     * COMMIT is ever sent to the server (Connection::commit()) - at that
     * point the transaction is guaranteed NOT committed, so classifying it as
     * "outcome unknown" (AmbiguousCommitException) would send callers on false
     * reconciliation work for a plain, fully-rolled-back failure.
     *
     * Reachable when a nested transaction rolled back (marking the connection
     * rollback-only) and an intermediate callback caught the failure and
     * continued.
     *
     * Expected: fail fast BEFORE the flush and BEFORE attempting the real COMMIT,
     * with a plain \RuntimeException naming the rollback-only cause - never
     * AmbiguousCommitException, and never a retry. Nothing is flushed: when a
     * deadlock is what failed the nested call, MySQL has rolled the transaction
     * back and the flush would store its rows at once, outside any transaction.
     */
    public function testRootTransactionFailsDeterministicallyWhenConnectionIsRollbackOnly(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->once();
        // Poisoned by a nested rollback whose exception was caught mid-chain
        // (the catch-and-continue anti-pattern).
        $conn->shouldReceive('isRollbackOnly')->andReturn(true);
        // The flag alone decides: the server is not asked.
        $conn->shouldReceive('getNativeConnection')->never();
        // Without the guards, the real commit() throws DBAL's
        // client-side rollback-only error - model it so the misclassification
        // reproduces; with the guards in place this is never reached.
        $conn->shouldReceive('commit')->andThrow(self::commitFailedRollbackOnly());
        // The transaction is still active, so the real ROLLBACK runs and succeeds.
        $conn->shouldReceive('rollBack')->once();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true);
        $em->shouldReceive('flush')->never();
        $em->shouldReceive('clear')->once();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        // Deterministic business-level failure on a live pair: no destructive recovery.
        $registry->shouldReceive('resetManager')->never();

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                return 'ok';
            });
            $this->fail('Expected the rollback-only failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(
                AmbiguousCommitException::class,
                $e,
                'A client-side rollback-only failure is deterministic (nothing was sent to the server) and must not be classified as ambiguous'
            );
            $this->assertStringContainsString('rollback-only', $e->getMessage());
        }
        $this->assertSame(1, $callCount, 'A deterministic rollback-only failure must never trigger the retry loop');
    }

    /**
     * The same guarantee when the flush is what marks the connection: the check
     * before the flush found it clean, then a Doctrine event listener of the
     * flush caught the failure of a nested transaction() call, and the flush
     * returned because it had nothing to write (UnitOfWork's "Nothing to do"
     * early return never touches the connection), so the root commit() is the
     * first commit call in the whole chain.
     *
     * Expected: fail fast BEFORE attempting the real COMMIT, with a plain
     * \RuntimeException naming the rollback-only cause - never
     * AmbiguousCommitException, and never a retry.
     */
    public function testRootTransactionFailsDeterministicallyWhenTheFlushMarksTheConnectionRollbackOnly(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->once();
        // false: check before the flush; true: check before the COMMIT
        $conn->shouldReceive('isRollbackOnly')->andReturn(false, true);
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL());
        // Without the pre-commit guard, the real commit() throws DBAL's
        // client-side rollback-only error - model it so the misclassification
        // reproduces; with the guard in place this is never reached.
        $conn->shouldReceive('commit')->andThrow(self::commitFailedRollbackOnly());
        // The transaction is still active, so the real ROLLBACK runs and succeeds.
        $conn->shouldReceive('rollBack')->once();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true);
        // Empty changeset: flush() returns without touching the connection.
        $em->shouldReceive('flush')->once();
        $em->shouldReceive('clear')->once();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        // Deterministic business-level failure on a live pair: no destructive recovery.
        $registry->shouldReceive('resetManager')->never();

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                return 'ok';
            });
            $this->fail('Expected the rollback-only failure to propagate');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(
                AmbiguousCommitException::class,
                $e,
                'A client-side rollback-only failure is deterministic (nothing was sent to the server) and must not be classified as ambiguous'
            );
            $this->assertStringContainsString('rollback-only', $e->getMessage());
        }
        $this->assertSame(1, $callCount, 'A deterministic rollback-only failure must never trigger the retry loop');
    }

    /**
     * When the ROOT rollback itself fails (typically the connection died during
     * the callback), safeRollback() must keep the original business exception -
     * but the manager/connection pair is now in an unknown state: DBAL zeroes the
     * nesting level before the physical rollback and only clears its rollback-only
     * flag after it succeeds, so the registry would otherwise keep an open EM
     * wired to a dead handle. Direct Registry consumers (repositories, serializers,
     * queue jobs reading outside transaction()) have no retry path and would fail
     * in a chain on a long-lived worker. The pair must be discarded: EM closed,
     * connection closed, fresh manager reset into the registry - while the
     * ORIGINAL exception still propagates and no retry happens.
     */
    public function testRootTransactionDiscardsManagerWhenRollbackFails(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->once();
        $conn->shouldReceive('commit')->never();
        $conn->shouldReceive('rollBack')
            ->once()
            ->andThrow(new TestRetryableException('connection died during rollback'));
        $conn->shouldReceive('close')->once();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        // Stays open throughout: a business error is not a flush failure
        $em->shouldReceive('isOpen')->andReturn(true);
        $em->shouldReceive('flush')->never();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->once();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                throw new \LogicException('business error with dying connection');
            });
            $this->fail('Expected the original business exception to propagate');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('business error with dying connection', $e->getMessage());
        }
        $this->assertSame(1, $callCount, 'A rollback failure must never trigger the retry loop');
    }

    /**
     * Nested transaction that returns null — ensures null is properly propagated.
     * Covers the SummitPromoCodeService pattern where inner TX returns null
     * when promo code is not the expected type.
     */
    public function testNestedTransactionReturnsNull(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $service = $this->service();
        $result = $service->transaction(function () {
            return null;
        });

        $this->assertNull($result);
    }

    /**
     * Root transaction with closed EntityManager — should reset before proceeding.
     */
    public function testRootTransactionResetsClosedEntityManager(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        $conn->shouldReceive('isTransactionActive')->andReturn(false);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->byDefault();
        $conn->shouldReceive('isRollbackOnly')->andReturn(false)->byDefault();
        $conn->shouldReceive('getNativeConnection')->andReturn(self::notPdoMySQL())->byDefault();
        $conn->shouldReceive('commit')->byDefault();
        $conn->shouldReceive('rollBack')->byDefault();
        $conn->shouldReceive('close')->byDefault();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(false); // EM is closed
        $em->shouldReceive('flush')->byDefault();
        $em->shouldReceive('clear')->byDefault();
        $em->shouldReceive('close')->byDefault();

        $freshEm = Mockery::mock(EntityManagerInterface::class);
        $freshEm->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $freshEm->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $freshEm->shouldReceive('isOpen')->andReturn(true);
        $freshEm->shouldReceive('flush')->once();
        $freshEm->shouldReceive('clear')->byDefault();
        $freshEm->shouldReceive('close')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($freshEm);

        $this->registry = $registry;

        $service = $this->service();
        $result = $service->transaction(function () {
            return 'from-fresh-em';
        });

        $this->assertSame('from-fresh-em', $result);
    }

    /**
     * A non-retryable failure in a ROOT transaction must discard the
     * UnitOfWork state ($em->clear()) after rolling back, so pending
     * persists/changesets from the failed callback cannot leak into the
     * NEXT transaction on the same EntityManager (phantom writes in
     * catch-and-continue loops), while staying non-destructive on the
     * connection/manager (no resetManager, no close).
     */
    public function testRootTransactionDiscardsPendingEntitiesAfterNonRetryableFailure(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->once();
        $conn->shouldReceive('commit')->never();
        $conn->shouldReceive('rollBack')->once();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        $em->shouldReceive('isOpen')->andReturn(true)->byDefault();
        $em->shouldReceive('flush')->never();
        $em->shouldReceive('clear')->once(); // the UoW discard under test
        $em->shouldReceive('close')->never();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->never();

        $this->registry = $registry;

        $service = $this->service();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('business error');

        $service->transaction(function () {
            throw new \RuntimeException('business error');
        });
    }

    /**
     * A callback that swallowed a nested flush failure returns normally with a
     * CLOSED EntityManager (ORM closes it on any failed flush). The root must
     * fail fast with a clear error BEFORE its own flush - instead of the opaque
     * EntityManagerClosed - must NOT retry, and must leave a live manager in
     * the registry (closed-EM reset branch).
     */
    public function testRootTransactionFailsFastWhenCallbackClosedEntityManager(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->once();
        $conn->shouldReceive('commit')->never();
        $conn->shouldReceive('rollBack')->once();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        // true: transaction() routing check; true: loop-top open check; false: post-callback
        // fail-fast check (repeats false so the closed-EM resetManager branch in the outer
        // catch fires too)
        $em->shouldReceive('isOpen')->andReturn(true, true, false);
        $em->shouldReceive('flush')->never();
        $em->shouldReceive('clear')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);

        $this->registry = $registry;

        $callCount = 0;
        $service = $this->service();

        try {
            $service->transaction(function () use (&$callCount) {
                $callCount++;
                return 'swallowed-inner-failure';
            });
            $this->fail('Expected fail-fast RuntimeException was not thrown');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('EntityManager was closed', $e->getMessage());
        }
        $this->assertSame(1, $callCount, 'Fail-fast must not trigger the retry loop');
    }

    /**
     * A rollback failure in the NESTED path must never replace the callback's
     * original exception: masking it would let the root classify the rollback
     * error (often reconnectable) instead of the business error, re-running
     * non-idempotent side effects on retry.
     */
    public function testNestedTransactionPreservesCallbackExceptionWhenRollbackFails(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $conn->shouldReceive('isTransactionActive')->andReturn(true);
        $conn->shouldReceive('rollBack')->once()->andThrow(new TestRetryableException('connection died during savepoint rollback'));
        $conn->shouldReceive('commit')->never();
        $em->shouldReceive('flush')->never();

        $service = $this->service();

        try {
            $service->transaction(function () {
                throw new \LogicException('inner business error');
            });
            $this->fail('Expected the callback exception to propagate');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('inner business error', $e->getMessage());
        }
    }

    /**
     * PHP \Error throwables from the callback must still reach the closed-EM
     * recovery branch: a TypeError with a closed EM must reset the manager so
     * direct Registry consumers get a live one afterwards.
     */
    public function testRootTransactionRecoversClosedManagerWhenCallbackThrowsError(): void
    {
        $conn = Mockery::mock(Connection::class);
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(1)->byDefault();
        // false: routing check picks the ROOT path; true: rollback check in the inner catch
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('setTransactionIsolation')->byDefault();
        $conn->shouldReceive('beginTransaction')->once();
        $conn->shouldReceive('commit')->never();
        $conn->shouldReceive('rollBack')->once();

        $em = Mockery::mock(EntityManagerInterface::class);
        $em->shouldReceive('getConnection')->andReturn($conn)->byDefault();
        $em->shouldReceive('getEventManager')->andReturn(new \Doctrine\Common\EventManager())->byDefault();
        // true: transaction() routing check; true: loop-top check; false: closed-EM
        // recovery check in the outer catch
        $em->shouldReceive('isOpen')->andReturn(true, true, false);
        $em->shouldReceive('flush')->never();
        $em->shouldReceive('clear')->byDefault();

        $registry = Mockery::mock(ManagerRegistry::class);
        $registry->shouldReceive('getManager')->with('default')->andReturn($em)->byDefault();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);

        $this->registry = $registry;

        $service = $this->service();

        $this->expectException(\TypeError::class);
        $this->expectExceptionMessage('boom');

        $service->transaction(function () {
            throw new \TypeError('boom');
        });
    }

    // ─────────────────────────────────────────────────────────────────────────
    // CONNECTION LOST AND CAUGHT BY THE CALLBACK
    //
    // DBAL closes a lost connection and resets its nesting level to 0. A callback
    // that caught that failure goes on with a connection that reports no
    // transaction: nothing may be flushed (the ORM would open and commit a
    // transaction of its own on the new connection), the attempt is retried.
    // ─────────────────────────────────────────────────────────────────────────

    public function testRootRetriesWithoutFlushingWhenTheConnectionLostItsTransaction(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        // attempt 1: 0 at the check before the flush; attempt 2: the transaction is there
        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(0, 1);
        $conn->shouldReceive('beginTransaction')->twice();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $attempts = 0;
        $result = $this->service()->transaction(function () use (&$attempts) {
            return ++$attempts;
        });

        $this->assertSame(2, $result);
    }

    public function testTransactionCallInsideARootThatLostItsTransactionIsRefusedAndNothingIsFlushed(): void
    {
        // isTransactionActive() stays false: the root path is picked, and inside the callback it means "lost"
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(0);
        $conn->shouldReceive('beginTransaction')->times(DoctrineTransactionService::MaxRetries);
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        $attempts = 0;
        $inner_ran = false;
        $thrown = null;
        try {
            $this->service()->transaction(function ($tx_service) use (&$attempts, &$inner_ran) {
                $attempts++;
                $tx_service->transaction(function () use (&$inner_ran) {
                    $inner_ran = true;
                });
            });
        } catch (\RuntimeException $ex) {
            $thrown = $ex;
        }

        $this->assertNotNull($thrown, 'the lost transaction must reach the caller once the retries are used up');
        $this->assertStringContainsString('lost its transaction', $thrown->getMessage());
        $this->assertFalse($inner_ran, 'a second root inside the unfinished one would commit on its own');
        $this->assertSame(DoctrineTransactionService::MaxRetries, $attempts);
    }

    public function testBeginThatFailsOnADeadConnectionReplacesTheManager(): void
    {
        [$em, $conn, $registry] = $this->buildMocks(transactionActive: false);

        // doctrine/dbal advances its nesting level before the driver begins: after the failure the
        // connection reports a transaction that does not exist
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        $conn->shouldReceive('beginTransaction')->once()->andThrow(new \LogicException('the begin failed'));
        $conn->shouldReceive('rollBack')->once()->andThrow(new \LogicException('There is no active transaction'));
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        $ran = false;
        $thrown = null;
        try {
            $this->service()->transaction(function () use (&$ran) {
                $ran = true;
            });
        } catch (\LogicException $ex) {
            $thrown = $ex;
        }

        $this->assertNotNull($thrown, 'the begin failure must reach the caller');
        $this->assertSame('the begin failed', $thrown->getMessage());
        $this->assertFalse($ran);
    }

    public function testFailureThrownAfterTheConnectionLostItsTransactionIsNotRetried(): void
    {
        [$em, $conn, $registry] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(0);
        $conn->shouldReceive('beginTransaction')->once();
        // not retried, but the pair whose connection lost the transaction is replaced
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        $attempts = 0;
        $thrown = null;
        try {
            $this->service()->transaction(function () use (&$attempts) {
                $attempts++;
                throw new \DomainException('business rule');
            });
        } catch (\DomainException $ex) {
            $thrown = $ex;
        }

        $this->assertNotNull($thrown, 'the failure of the callback must reach the caller');
        $this->assertSame(1, $attempts, 'only the lost transaction itself is retried');
    }

    public function testErrorThrownAfterTheConnectionLostItsTransactionReplacesTheManager(): void
    {
        [$em, $conn, $registry] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(0);
        $conn->shouldReceive('beginTransaction')->once();
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);

        $this->expectException(\TypeError::class);

        $this->service()->transaction(function () {
            throw new \TypeError('not an exception');
        });
    }

    public function testNestedTransactionDoesNotFlushWhenTheConnectionLostItsTransaction(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(0);
        $conn->shouldReceive('beginTransaction')->once();
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('lost its transaction');

        $this->service()->transaction(function () {
            return 'the callback caught the connection failure';
        });
    }

    public function testAfterCommitInsideARootThatLostItsTransactionWaitsForTheRetry(): void
    {
        // isTransactionActive() stays false, as the connection reports after the loss
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('getTransactionNestingLevel')->andReturn(0, 1);

        $ran = 0;
        $ran_inside_the_callback = [];
        $this->service()->transaction(function ($tx_service) use (&$ran, &$ran_inside_the_callback) {
            $tx_service->afterCommit(function () use (&$ran) {
                $ran++;
            });
            $ran_inside_the_callback[] = $ran;
        });

        $this->assertSame([0, 0], $ran_inside_the_callback, 'the closure must not run before the outermost commit');
        $this->assertSame(1, $ran, 'the closure of the lost attempt is dropped, the retry runs its own once');
    }

    // ─────────────────────────────────────────────────────────────────────────
    // CHECK BEFORE THE FLUSH
    //
    // MySQL rolls the whole transaction back on a deadlock, while DBAL still
    // counts it as open. A callback that caught the deadlock returns to a flush
    // that would store its rows at once, outside any transaction. PDO knows the
    // transaction is gone only after the next successful statement, so the
    // service sends DO 0 and asks it. A connection that is not PDO MySQL is not
    // asked. DoctrineTransactionServiceDeadlockTest proves it with a real deadlock.
    // ─────────────────────────────────────────────────────────────────────────

    public function testStatementIsSentBeforePdoMySQLIsAskedForTheTransactionAndBeforeTheFlush(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $pdo = self::pdo('mysql');
        $conn->shouldReceive('getNativeConnection')->andReturn($pdo);
        // in this order: PDO reports the state the server sent with its last answer
        $conn->shouldReceive('executeStatement')->with('DO 0')->once()->globally()->ordered();
        $pdo->shouldReceive('inTransaction')->once()->andReturn(true)->globally()->ordered();
        $em->shouldReceive('flush')->once()->globally()->ordered();
        $conn->shouldReceive('commit')->once()->globally()->ordered();

        $result = $this->service()->transaction(function () {
            return 'committed';
        });

        $this->assertSame('committed', $result);
    }

    public function testRootRetriesWithoutFlushingWhenMySQLRolledTheTransactionBack(): void
    {
        [$em, $conn, $registry] = $this->buildMocks(transactionActive: false);

        // attempt 1: the transaction is gone at the check before the flush; attempt 2: it is there
        $pdo = self::pdo('mysql');
        $pdo->shouldReceive('inTransaction')->twice()->andReturn(false, true);
        $conn->shouldReceive('getNativeConnection')->andReturn($pdo);
        $conn->shouldReceive('executeStatement')->with('DO 0')->twice();
        // false: routing check picks the ROOT path; true: DBAL still counts the transaction as open
        $conn->shouldReceive('isTransactionActive')->andReturn(false, true);
        // PDO has no transaction to roll back: that failure must not replace the retryable one
        $conn->shouldReceive('rollBack')->once()->andThrow(new \LogicException('There is no active transaction'));
        // the retry runs on a new manager and connection
        $registry->shouldReceive('resetManager')->with('default')->once()->andReturn($em);
        $conn->shouldReceive('beginTransaction')->twice();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $attempts = 0;
        $result = $this->service()->transaction(function () use (&$attempts) {
            return ++$attempts;
        });

        $this->assertSame(2, $result);
    }

    public function testMySQLRollingTheTransactionBackOnEveryAttemptReachesTheCallerAndNothingIsFlushed(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $pdo = self::pdo('mysql');
        $pdo->shouldReceive('inTransaction')->andReturn(false);
        $conn->shouldReceive('getNativeConnection')->andReturn($pdo);
        $conn->shouldReceive('executeStatement')->with('DO 0')->times(DoctrineTransactionService::MaxRetries);
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        $attempts = 0;
        $thrown = null;
        try {
            $this->service()->transaction(function () use (&$attempts) {
                $attempts++;
            });
        } catch (TransactionLostException $ex) {
            $thrown = $ex;
        }

        $this->assertNotNull($thrown, 'the lost transaction must reach the caller once the retries are used up');
        $this->assertStringContainsString('lost its transaction', $thrown->getMessage());
        $this->assertSame(DoctrineTransactionService::MaxRetries, $attempts);
    }

    public function testNestedTransactionDoesNotFlushWhenMySQLRolledTheTransactionBack(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: true);

        $pdo = self::pdo('mysql');
        $pdo->shouldReceive('inTransaction')->once()->andReturn(false);
        $conn->shouldReceive('getNativeConnection')->andReturn($pdo);
        $conn->shouldReceive('executeStatement')->with('DO 0')->once();
        $conn->shouldReceive('beginTransaction')->once();
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();

        // retryable: the outermost call, which this one propagates to, runs the whole unit of work again
        $this->expectException(TransactionLostException::class);
        $this->expectExceptionMessage('runNestedTransaction the connection lost its transaction');

        $this->service()->transaction(function () {
            return 'the callback caught the deadlock';
        });
    }

    public function testNestedTransactionDoesNotFlushWhenConnectionIsRollbackOnly(): void
    {
        [$em, $conn, $registry] = $this->buildMocks(transactionActive: true);

        // a deeper nested call rolled back, and this callback caught its failure
        $conn->shouldReceive('isRollbackOnly')->andReturn(true);
        // The flag alone decides: the server is not asked.
        $conn->shouldReceive('getNativeConnection')->never();
        $conn->shouldReceive('beginTransaction')->once();
        $conn->shouldReceive('rollBack')->once();
        $em->shouldReceive('flush')->never();
        $conn->shouldReceive('commit')->never();
        // nested: recovery is left to the root
        $registry->shouldReceive('resetManager')->never();

        $thrown = null;
        try {
            $this->service()->transaction(function () {
                return 'the callback caught the nested failure';
            });
        } catch (\RuntimeException $ex) {
            $thrown = $ex;
        }

        $this->assertNotNull($thrown, 'the nested call must fail instead of flushing');
        $this->assertStringContainsString('runNestedTransaction the connection is marked rollback-only', $thrown->getMessage());
        $this->assertFalse($this->service()->shouldReconnect($thrown), 'a caught nested failure must never be retried');
    }

    public function testNoStatementIsSentToAPdoConnectionThatIsNotMySQL(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $pdo = self::pdo('sqlite');
        $pdo->shouldReceive('inTransaction')->never();
        $conn->shouldReceive('getNativeConnection')->once()->andReturn($pdo);
        $conn->shouldReceive('executeStatement')->never();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $result = $this->service()->transaction(function () {
            return 'committed';
        });

        $this->assertSame('committed', $result);
    }

    public function testNoStatementIsSentToANativeConnectionThatIsNotPdo(): void
    {
        [$em, $conn] = $this->buildMocks(transactionActive: false);

        $conn->shouldReceive('getNativeConnection')->once()->andReturn(self::notPdoMySQL());
        $conn->shouldReceive('executeStatement')->never();
        $em->shouldReceive('flush')->once();
        $conn->shouldReceive('commit')->once();

        $result = $this->service()->transaction(function () {
            return 'committed';
        });

        $this->assertSame('committed', $result);
    }
}

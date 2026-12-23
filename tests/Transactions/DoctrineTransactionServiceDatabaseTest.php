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
use Doctrine\DBAL\Event\TransactionBeginEventArgs;
use Doctrine\DBAL\Event\TransactionCommitEventArgs;
use Doctrine\DBAL\Events;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\TransactionIsolationLevel;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events as OrmEvents;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\AssertionFailedError;
use RuntimeException;
use services\utils\AmbiguousCommitException;
use services\utils\DoctrineTransactionService;
use services\utils\TransactionLostException;
use Tests\TestCase;
use Tests\Transactions\Entities\TxTestItem;

/**
 * DoctrineTransactionService against a real database, with the doctrine/dbal version installed: a SQLite file, or
 * MySQL when TX_TEST_MYSQL_HOST (and TX_TEST_MYSQL_PORT, _USER, _PASSWORD, _DATABASE) is set; the MySQL only cases
 * are skipped on SQLite. A nested call runs inside the outer transaction, so a failure inside it rolls back and retries
 * the whole unit of work, never the inner part alone, and the post commit actions run only once the outermost
 * transaction committed.
 */
final class DoctrineTransactionServiceDatabaseTest extends TestCase
{
    private const Table = 'tx_test_item';

    private string $path;

    private TestManagerRegistry $registry;

    private DoctrineTransactionService $tx_service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'tx_service_test_');
        $this->registry = new TestManagerRegistry(TestManagerRegistry::connectionParams($this->path));
        $this->tx_service = new DoctrineTransactionService($this->registry, TestManagerRegistry::Name);
        $metadata = [$this->em()->getClassMetadata(TxTestItem::class)];
        $schema_tool = new SchemaTool($this->em());
        $schema_tool->dropSchema($metadata);
        $schema_tool->createSchema($metadata);
    }

    protected function tearDown(): void
    {
        $this->connection()->close();
        @unlink($this->path);
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        // always the live one: a retry, or a failure that closed it, replaces the manager and its connection
        return $this->registry->getManager(TestManagerRegistry::Name);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }

    private function requireMySQL(): void
    {
        if (!$this->registry->isMySQL()) {
            $this->markTestSkipped('needs MySQL: set TX_TEST_MYSQL_HOST');
        }
    }

    /**
     * Committed labels, read by another client of the database.
     */
    private function committedLabels(): array
    {
        $other = $this->registry->newConnection();
        try {
            return $other->fetchFirstColumn(sprintf('SELECT label FROM %s ORDER BY id', self::Table));
        } finally {
            $other->close();
        }
    }

    private function insert(string $label): void
    {
        $this->connection()->insert(self::Table, ['label' => $label]);
    }

    private function labels(): array
    {
        return $this->connection()->fetchFirstColumn(sprintf('SELECT label FROM %s ORDER BY id', self::Table));
    }

    /**
     * Runs the work and returns the RuntimeException it threw, null when it threw none. A failed assertion of the
     * work is rethrown: PHPUnit's assertion errors are RuntimeExceptions too.
     */
    private function thrownBy(Closure $work): ?RuntimeException
    {
        try {
            $work();
        } catch (AssertionFailedError $ex) {
            throw $ex;
        } catch (RuntimeException $ex) {
            return $ex;
        }
        return null;
    }

    /**
     * Another client kills the connection of the entity manager: its next statement fails with a ConnectionLost,
     * and DBAL closes it and resets its nesting level.
     */
    private function killConnection(): void
    {
        $id = (int)$this->connection()->fetchOne('SELECT CONNECTION_ID()');
        $other = $this->registry->newConnection();
        try {
            $other->executeStatement(sprintf('KILL %d', $id));
        } finally {
            $other->close();
        }
    }

    /**
     * What a callback that catches every exception does with a lost connection: it goes on.
     */
    private function queryAndSwallowTheFailure(): void
    {
        try {
            $this->connection()->fetchOne('SELECT 1');
        } catch (\Exception $ex) {
            // caught and ignored
        }
    }

    /**
     * An ORM onFlush listener that runs the work once, during the next flush that has changes to store.
     */
    private function onTheNextFlush(Closure $work): void
    {
        $listener = new class($work) {
            public function __construct(private ?Closure $work)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                $work = $this->work;
                $this->work = null;
                if ($work !== null) {
                    $work();
                }
            }
        };
        $this->em()->getEventManager()->addEventListener(OrmEvents::onFlush, $listener);
    }

    /**
     * A doctrine/dbal 3 onTransactionBegin listener that fails once, when the connection reaches that nesting
     * level: the begin throws after it opened the level.
     */
    private function failTheBeginAtLevel(int $level): void
    {
        $listener = new class($level) {
            public function __construct(private int $level)
            {
            }

            public function onTransactionBegin(TransactionBeginEventArgs $args): void
            {
                if ($args->getConnection()->getTransactionNestingLevel() === $this->level) {
                    $this->level = 0;
                    throw new RuntimeException('the begin listener failed');
                }
            }
        };
        $this->connection()->getEventManager()->addEventListener(Events::onTransactionBegin, $listener);
    }

    public function testRootTransactionCommits(): void
    {
        $result = $this->tx_service->transaction(function () {
            $this->insert('root');
            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertEquals(['root'], $this->labels());
        $this->assertFalse($this->connection()->isTransactionActive());
    }

    public function testNestedTransactionIsRolledBackWithTheOuterOne(): void
    {
        $ex = $this->thrownBy(fn() => $this->tx_service->transaction(function () {
            $this->tx_service->transaction(function () {
                $this->insert('inner');
            });
            throw new RuntimeException('outer fails after the inner transaction returned');
        }));
        $this->assertNotNull($ex, 'the outer transaction should have thrown');
        $this->assertEquals('outer fails after the inner transaction returned', $ex->getMessage());

        // the inner work was not committed on its own
        $this->assertEquals([], $this->labels());
    }

    public function testRetryableFailureInsideANestedTransactionRetriesTheWholeUnitOfWork(): void
    {
        $outer_runs = 0;
        $inner_runs = 0;

        $this->tx_service->transaction(function () use (&$outer_runs, &$inner_runs) {
            $outer_runs++;
            $this->insert(sprintf('outer %d', $outer_runs));
            $this->tx_service->transaction(function () use (&$inner_runs) {
                $inner_runs++;
                $this->insert(sprintf('inner %d', $inner_runs));
                if ($inner_runs === 1)
                    throw new TestRetryableException('Deadlock found when trying to get lock');
            });
        });

        // the outer closure ran again together with the inner one
        $this->assertEquals(2, $outer_runs);
        $this->assertEquals(2, $inner_runs);
        // only the second attempt was committed, as one unit
        $this->assertEquals(['outer 2', 'inner 2'], $this->labels());
    }

    public function testNonRetryableFailureInsideANestedTransactionReachesTheCaller(): void
    {
        $outer_runs = 0;

        $ex = $this->thrownBy(function () use (&$outer_runs) {
            $this->tx_service->transaction(function () use (&$outer_runs) {
                $outer_runs++;
                $this->insert('outer');
                $this->tx_service->transaction(function () {
                    throw new RuntimeException('inner fails');
                });
            });
        });
        $this->assertNotNull($ex, 'the transaction should have thrown');
        $this->assertEquals('inner fails', $ex->getMessage());

        $this->assertEquals(1, $outer_runs);
        $this->assertEquals([], $this->labels());
    }

    public function testNestedFailureSwallowedByTheCallerDoesNotCommitPartOfTheUnitOfWork(): void
    {
        $outer_runs = 0;

        $ex = $this->thrownBy(function () use (&$outer_runs) {
            $this->tx_service->transaction(function () use (&$outer_runs) {
                $outer_runs++;
                $this->insert('outer');
                try {
                    $this->tx_service->transaction(function () {
                        $this->insert('inner half');
                        throw new TestRetryableException('Deadlock found when trying to get lock');
                    });
                } catch (TestRetryableException $ex) {
                    // a caller in between that catches the failure, like a security policy does
                }
                $this->insert('outer after');
            });
        });

        // nothing of the unit of work was committed, and it was not run again
        $this->assertEquals([], $this->labels());
        $this->assertEquals(1, $outer_runs);

        $this->assertNotNull($ex, 'the outermost commit should have failed');
        $this->assertNotInstanceOf(AmbiguousCommitException::class, $ex);
        $this->assertStringContainsString('rollback-only', $ex->getMessage());

        // the connection is usable and no transaction is left open
        $this->tx_service->transaction(function () {
            $this->insert('after');
        });
        $this->assertEquals(['after'], $this->labels());
    }

    public function testAfterCommitOutsideATransactionRunsImmediately(): void
    {
        $runs = 0;

        $this->tx_service->afterCommit(function () use (&$runs) {
            $runs++;
        });

        $this->assertSame(1, $runs);
    }

    public function testAfterCommitRunsOnceTheOutermostTransactionCommitted(): void
    {
        $seen = [];

        $this->tx_service->transaction(function () use (&$seen) {
            $this->insert('outer');
            $this->tx_service->afterCommit(function () use (&$seen) {
                // runs outside the transaction, and sees the committed row
                $seen[] = ['outer', $this->connection()->isTransactionActive(), $this->labels()];
            });
            $this->tx_service->transaction(function () use (&$seen) {
                $this->insert('inner');
                $this->tx_service->afterCommit(function () use (&$seen) {
                    $seen[] = ['inner', $this->connection()->isTransactionActive(), $this->labels()];
                });
            });
            // the nested call returned: its action still waits for the outermost commit
            $this->assertSame([], $seen);
        });

        $this->assertEquals([
            ['outer', false, ['outer', 'inner']],
            ['inner', false, ['outer', 'inner']],
        ], $seen);
    }

    public function testAfterCommitIsDiscardedWhenTheTransactionRollsBack(): void
    {
        $runs = 0;

        $ex = $this->thrownBy(function () use (&$runs) {
            $this->tx_service->transaction(function () use (&$runs) {
                $this->insert('outer');
                $this->tx_service->afterCommit(function () use (&$runs) {
                    $runs++;
                });
                throw new RuntimeException('business error');
            });
        });
        $this->assertNotNull($ex, 'the transaction should have thrown');
        $this->assertEquals('business error', $ex->getMessage());

        $this->assertSame(0, $runs);
        $this->assertEquals([], $this->labels());

        // the discarded action does not run with the next transaction either
        $this->tx_service->transaction(function () {
            $this->insert('next');
        });
        $this->assertSame(0, $runs);
    }

    public function testAfterCommitOfAFailedAttemptIsDiscardedAndTheRetryRunsItOnce(): void
    {
        $attempts = 0;
        $runs = [];

        $this->tx_service->transaction(function () use (&$attempts, &$runs) {
            $attempts++;
            $attempt = $attempts;
            $this->insert(sprintf('attempt %d', $attempt));
            $this->tx_service->afterCommit(function () use (&$runs, $attempt) {
                $runs[] = $attempt;
            });
            if ($attempt === 1)
                throw new TestRetryableException('Deadlock found when trying to get lock');
        });

        $this->assertSame(2, $attempts);
        $this->assertSame([2], $runs);
        $this->assertEquals(['attempt 2'], $this->labels());
    }

    public function testFailingAfterCommitActionDoesNotFailTheCommittedTransaction(): void
    {
        $runs = [];

        $result = $this->tx_service->transaction(function () use (&$runs) {
            $this->insert('committed');
            $this->tx_service->afterCommit(function () {
                throw new RuntimeException('post commit failure');
            });
            $this->tx_service->afterCommit(function () use (&$runs) {
                $runs[] = 'second';
            });
            return 'done';
        });

        $this->assertSame('done', $result);
        $this->assertSame(['second'], $runs);
        $this->assertEquals(['committed'], $this->labels());
    }

    public function testAfterCommitActionWhoseOwnTransactionFailsDoesNotDropTheRestOfTheBatch(): void
    {
        $runs = [];

        $this->tx_service->transaction(function () use (&$runs) {
            $this->insert('committed');
            $this->tx_service->afterCommit(function () {
                // a post commit action that runs a transaction of its own, which fails
                $this->tx_service->transaction(function () {
                    $this->insert('lost');
                    throw new RuntimeException('post commit transaction failure');
                });
            });
            $this->tx_service->afterCommit(function () use (&$runs) {
                $runs[] = 'second';
            });
        });

        $this->assertSame(['second'], $runs);
        $this->assertEquals(['committed'], $this->labels());
    }

    public function testAfterCommitRegisteredByAPostCommitTransactionRunsWhenThatOneCommits(): void
    {
        $runs = [];

        $this->tx_service->transaction(function () use (&$runs) {
            $this->tx_service->afterCommit(function () use (&$runs) {
                $runs[] = 'first';
                $this->tx_service->transaction(function () use (&$runs) {
                    $this->insert('post commit');
                    $this->tx_service->afterCommit(function () use (&$runs) {
                        $runs[] = 'chained';
                    });
                });
            });
        });

        $this->assertSame(['first', 'chained'], $runs);
        $this->assertEquals(['post commit'], $this->labels());
    }

    public function testNestedCallFlushesEntitiesSoTheirIdsExistBeforeTheOutermostCommit(): void
    {
        [$outer, $inner] = $this->tx_service->transaction(function () {
            $outer = new TxTestItem('outer');
            $this->em()->persist($outer);
            $inner = $this->tx_service->transaction(function () {
                $item = new TxTestItem('inner');
                $this->em()->persist($item);
                return $item;
            });
            // the nested call flushed both, inside the transaction that is still open
            $this->assertNotNull($outer->getId());
            $this->assertNotNull($inner->getId());
            $this->assertTrue($this->connection()->isTransactionActive());
            return [$outer, $inner];
        });

        $this->assertEquals(['outer', 'inner'], $this->committedLabels());
        $this->assertLessThan($inner->getId(), $outer->getId());
    }

    public function testUniqueViolationInANestedFlushCaughtByTheCallerDoesNotCommitTheRest(): void
    {
        $this->insert('taken');
        $outer_runs = 0;

        $ex = $this->thrownBy(function () use (&$outer_runs) {
            $this->tx_service->transaction(function () use (&$outer_runs) {
                $outer_runs++;
                $this->em()->persist(new TxTestItem('outer'));
                try {
                    $this->tx_service->transaction(function () {
                        $this->em()->persist(new TxTestItem('taken'));
                    });
                    $this->fail('the nested flush should have violated the unique label');
                } catch (UniqueConstraintViolationException $ex) {
                    // a caller in between that catches the failure and goes on
                }
                // MySQL keeps the transaction open after a duplicate key error: without the guard this row commits
                $this->insert('outer after');
            });
        });
        $this->assertNotNull($ex, 'the outermost transaction should have failed');
        $this->assertNotInstanceOf(AmbiguousCommitException::class, $ex);
        $this->assertStringContainsString('EntityManager was closed', $ex->getMessage());

        $this->assertEquals(1, $outer_runs);
        $this->assertEquals(['taken'], $this->committedLabels());

        // the closed entity manager was replaced in the registry, the next transaction works
        $this->assertTrue($this->em()->isOpen());
        $this->tx_service->transaction(function () {
            $this->em()->persist(new TxTestItem('after'));
        });
        $this->assertEquals(['taken', 'after'], $this->committedLabels());
    }

    public function testRowsFlushedByANestedCallStayInvisibleToOtherClientsUntilTheOutermostCommit(): void
    {
        $this->requireMySQL();

        $seen_inside = $this->tx_service->transaction(function () {
            $this->tx_service->transaction(function () {
                $this->em()->persist(new TxTestItem('inner'));
            });
            // the nested call returned without committing anything
            return $this->committedLabels();
        });

        $this->assertEquals([], $seen_inside);
        $this->assertEquals(['inner'], $this->committedLabels());
    }

    public function testRowLockTakenInANestedCallIsHeldUntilTheOutermostCommit(): void
    {
        $this->requireMySQL();
        $this->insert('locked');
        $id = (int)$this->connection()->lastInsertId();
        $other = $this->registry->newConnection();

        try {
            $this->tx_service->transaction(function () use ($id, $other) {
                $this->tx_service->transaction(function () use ($id) {
                    $item = $this->em()->find(TxTestItem::class, $id, LockMode::PESSIMISTIC_WRITE);
                    $item->setLabel('changed');
                });
                try {
                    $other->fetchOne(sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE NOWAIT', self::Table), [$id]);
                    $this->fail('the row lock of the nested call should still be held');
                } catch (\Doctrine\DBAL\Exception $ex) {
                    $this->assertStringContainsString('NOWAIT', $ex->getMessage());
                }
            });

            // released by the outermost commit
            $this->assertEquals($id, $other->fetchOne(sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE NOWAIT', self::Table), [$id]));
        } finally {
            $other->close();
        }
        $this->assertEquals(['changed'], $this->committedLabels());
    }

    public function testLockWaitTimeoutInsideANestedCallRetriesTheWholeUnitOfWork(): void
    {
        $this->requireMySQL();
        $this->insert('contended');
        $id = (int)$this->connection()->lastInsertId();

        // another client holds the row lock
        $blocker = $this->registry->newConnection();
        $blocker->beginTransaction();
        $blocker->fetchOne(sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', self::Table), [$id]);

        $attempts = 0;
        try {
            $this->tx_service->transaction(function () use (&$attempts, $blocker, $id) {
                $attempts++;
                $this->connection()->executeStatement('SET SESSION innodb_lock_wait_timeout = 1');
                $this->insert(sprintf('attempt %d', $attempts));
                if ($attempts === 2) {
                    // the other client is done before the retry asks for the lock again
                    $blocker->commit();
                }
                $this->tx_service->transaction(function () use ($id) {
                    // the first attempt waits 1s and gets MySQL 1205, a RetryableException
                    $this->connection()->fetchOne(sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', self::Table), [$id]);
                });
            });
        } finally {
            $blocker->close();
        }

        $this->assertSame(2, $attempts);
        $this->assertEquals(['contended', 'attempt 2'], $this->committedLabels());
    }

    public function testConnectionLostAndCaughtByTheCallbackRetriesTheWholeUnitOfWork(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts) {
            $attempts++;
            $this->em()->persist(new TxTestItem(sprintf('before %d', $attempts)));
            $this->em()->flush();
            if ($attempts === 1) {
                // the rows written so far are gone with the connection
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
            }
            $this->em()->persist(new TxTestItem(sprintf('after %d', $attempts)));
        });

        $this->assertSame(2, $attempts);
        // without the retry "after 1" would be committed alone, by the flush of the outermost call
        $this->assertEquals(['before 2', 'after 2'], $this->committedLabels());
    }

    public function testTransactionCallAfterACaughtConnectionLossDoesNotCommitOnItsOwn(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $committed_by_the_second_call = null;
        $this->tx_service->transaction(function () use (&$attempts, &$committed_by_the_second_call) {
            $attempts++;
            $this->em()->persist(new TxTestItem(sprintf('before %d', $attempts)));
            $this->em()->flush();
            if ($attempts === 1) {
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
            }
            try {
                $this->tx_service->transaction(function () use ($attempts) {
                    $this->em()->persist(new TxTestItem(sprintf('second call %d', $attempts)));
                });
            } finally {
                if ($attempts === 1) {
                    $committed_by_the_second_call = $this->committedLabels();
                }
            }
        });

        $this->assertSame(2, $attempts);
        $this->assertSame([], $committed_by_the_second_call, 'a root started inside the unfinished one commits on its own');
        $this->assertEquals(['before 2', 'second call 2'], $this->committedLabels());
    }

    public function testNestedCallThatCaughtAConnectionLossDoesNotFlush(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts) {
            $attempts++;
            $this->em()->persist(new TxTestItem(sprintf('outer before %d', $attempts)));
            $this->em()->flush();
            try {
                $this->tx_service->transaction(function () use ($attempts) {
                    if ($attempts === 1) {
                        $this->killConnection();
                        $this->queryAndSwallowTheFailure();
                    }
                    $this->em()->persist(new TxTestItem(sprintf('nested %d', $attempts)));
                });
            } catch (\Exception $ex) {
                // the caller of the nested call catches everything too, and goes on
            }
            $this->em()->persist(new TxTestItem(sprintf('outer after %d', $attempts)));
        });

        $this->assertSame(2, $attempts);
        $this->assertEquals(['outer before 2', 'nested 2', 'outer after 2'], $this->committedLabels());
    }

    public function testAfterCommitRegisteredAfterACaughtConnectionLossWaitsForTheRetry(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $ran = [];
        $this->tx_service->transaction(function () use (&$attempts, &$ran) {
            $attempts++;
            $this->insert(sprintf('attempt %d', $attempts));
            if ($attempts === 1) {
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
            }
            $this->tx_service->afterCommit(function () use (&$ran, $attempts) {
                $ran[] = sprintf('of attempt %d, committed: %s', $attempts, implode(',', $this->committedLabels()));
            });
        });

        $this->assertSame(['of attempt 2, committed: attempt 2'], $ran);
    }

    public function testConnectionLostOnEveryAttemptCommitsNothingAndReachesTheCaller(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $ex = $this->thrownBy(function () use (&$attempts) {
            $this->tx_service->transaction(function () use (&$attempts) {
                $attempts++;
                $this->em()->persist(new TxTestItem(sprintf('before %d', $attempts)));
                $this->em()->flush();
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
                $this->em()->persist(new TxTestItem(sprintf('after %d', $attempts)));
            });
        });

        $this->assertSame(DoctrineTransactionService::MaxRetries, $attempts);
        $this->assertInstanceOf(TransactionLostException::class, $ex, 'the lost transaction must reach the caller once the retries are used up');
        $this->assertSame([], $this->committedLabels());
    }

    public function testFailureThrownAfterACaughtConnectionLossReachesTheCallerWithoutARetry(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $ex = $this->thrownBy(function () use (&$attempts) {
            $this->tx_service->transaction(function () use (&$attempts) {
                $attempts++;
                $this->em()->persist(new TxTestItem(sprintf('before %d', $attempts)));
                $this->em()->flush();
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
                $this->em()->persist(new TxTestItem(sprintf('after %d', $attempts)));
                throw new \UnexpectedValueException('business rule');
            });
        });

        $this->assertInstanceOf(\UnexpectedValueException::class, $ex);
        $this->assertSame(1, $attempts, 'only the lost transaction itself is retried');
        $this->assertSame([], $this->committedLabels());

        // the service is usable again
        $this->tx_service->transaction(function () {
            $this->em()->persist(new TxTestItem('next'));
        });
        $this->assertEquals(['next'], $this->committedLabels());
    }

    public function testFailureAfterACaughtConnectionLossDoesNotBreakTheNextTransaction(): void
    {
        $this->requireMySQL();

        $ex = $this->thrownBy(function () {
            $this->tx_service->transaction(function () {
                try {
                    $this->tx_service->transaction(function () {
                        throw new RuntimeException('the nested call fails');
                    });
                } catch (RuntimeException $caught) {
                    // caught: the connection is rollback-only from here on
                }
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
                throw new \UnexpectedValueException('business rule');
            });
        });
        $this->assertInstanceOf(\UnexpectedValueException::class, $ex);

        // doctrine/dbal keeps the rollback-only flag of a connection it closed, so on that same connection
        // the next transaction could not commit
        $this->tx_service->transaction(function () {
            $this->em()->persist(new TxTestItem('next'));
        });
        $this->assertEquals(['next'], $this->committedLabels());
    }

    public function testAfterCommitRegisteredByAFlushListenerThatCaughtAConnectionLossIsNotRun(): void
    {
        $this->requireMySQL();

        $ran = [];
        // the listener runs inside the flush of the outermost call, once its closure has returned
        $this->onTheNextFlush(function () use (&$ran) {
            $this->killConnection();
            $this->queryAndSwallowTheFailure();
            $this->tx_service->afterCommit(function () use (&$ran) {
                $ran[] = sprintf('committed: %s', implode(',', $this->committedLabels()));
            });
            throw new \UnexpectedValueException('the listener failed');
        });

        $ex = $this->thrownBy(function () {
            $this->tx_service->transaction(function () {
                $this->em()->persist(new TxTestItem('pending'));
            });
        });

        $this->assertInstanceOf(\UnexpectedValueException::class, $ex);
        $this->assertSame([], $ran, 'the post commit action ran for a transaction that was not committed');
        $this->assertSame([], $this->committedLabels());
    }

    public function testConnectionLostAndSwallowedByAFlushListenerRetriesTheWholeUnitOfWork(): void
    {
        $this->requireMySQL();

        // the listener loses the connection, swallows the failure and lets the flush go on
        $this->onTheNextFlush(function () {
            $this->killConnection();
            $this->queryAndSwallowTheFailure();
        });

        $attempts = 0;
        $ex = $this->thrownBy(function () use (&$attempts) {
            $this->tx_service->transaction(function () use (&$attempts) {
                $attempts++;
                $this->insert('direct');
                $this->em()->persist(new TxTestItem('pending'));
            });
        });

        $labels = $this->committedLabels();
        sort($labels);
        $this->assertSame(
            ['thrown' => null, 'attempts' => 2, 'committed' => ['direct', 'pending']],
            ['thrown' => $ex === null ? null : get_class($ex), 'attempts' => $attempts, 'committed' => $labels],
            'the ORM committed the pending entities alone on the connection the listener reopened'
        );
    }

    public function testConnectionLostAndSwallowedByAFlushListenerDuringAFlushOfTheClosureRetriesTheWholeUnitOfWork(): void
    {
        $this->requireMySQL();

        $this->onTheNextFlush(function () {
            $this->killConnection();
            $this->queryAndSwallowTheFailure();
        });

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts) {
            $attempts++;
            $this->em()->persist(new TxTestItem('pending ' . $attempts));
            $this->em()->flush();
            $this->insert('direct ' . $attempts);
        });

        $this->assertSame(2, $attempts);
        $this->assertEquals(['pending 2', 'direct 2'], $this->committedLabels());
    }

    public function testFlushOfTheClosureAfterItSwallowedAConnectionLossStoresNothingAndIsRetried(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts) {
            $attempts++;
            $this->em()->persist(new TxTestItem('pending ' . $attempts));
            if ($attempts === 1) {
                $this->killConnection();
                $this->queryAndSwallowTheFailure();
            }
            $this->em()->flush();
        });

        $this->assertSame(2, $attempts);
        $this->assertEquals(['pending 2'], $this->committedLabels(), 'the flush stored the entity alone, outside the transaction');
    }

    public function testConnectionLostDuringAFlushOfTheClosureAndCaughtRetriesTheWholeUnitOfWork(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts) {
            $attempts++;
            $this->em()->persist(new TxTestItem(sprintf('item %d', $attempts)));
            if ($attempts === 1) {
                $this->killConnection();
            }
            try {
                // on the dead connection the flush fails and the ORM closes the entity manager
                $this->em()->flush();
            } catch (\Exception $ex) {
                // caught and ignored
            }
        });

        $this->assertSame(2, $attempts);
        $this->assertEquals(['item 2'], $this->committedLabels());
    }

    public function testConnectionLostDuringAFlushOfANestedClosureAndCaughtRetriesTheWholeUnitOfWork(): void
    {
        $this->requireMySQL();

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts) {
            $attempts++;
            $this->insert(sprintf('outer %d', $attempts));
            $this->tx_service->transaction(function () use ($attempts) {
                $this->em()->persist(new TxTestItem(sprintf('nested %d', $attempts)));
                if ($attempts === 1) {
                    $this->killConnection();
                }
                try {
                    $this->em()->flush();
                } catch (\Exception $ex) {
                    // caught and ignored
                }
            });
        });

        $this->assertSame(2, $attempts);
        $this->assertEquals(['outer 2', 'nested 2'], $this->committedLabels());
    }

    public function testRetryRunsTheClosureAgainOnANewEntityManagerAndAnEntityLoadedOutsideItIsNotStored(): void
    {
        $this->insert('old');
        $id = (int)$this->connection()->lastInsertId();
        $first_manager = $this->em();
        $loaded_outside = $first_manager->find(TxTestItem::class, $id);

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts, $loaded_outside) {
            $attempts++;
            $loaded_outside->setLabel('new');
            if ($attempts === 1)
                throw new TestRetryableException('Deadlock found when trying to get lock');
        });

        $this->assertSame(2, $attempts);
        $this->assertNotSame($first_manager, $this->em(), 'the retry replaces the entity manager');
        // the entity belongs to the discarded manager: the second run changed an object the new one does not
        // know, the flush had nothing to write and the call returned with no error
        $this->assertEquals(['old'], $this->committedLabels());
    }

    public function testEntityLoadedInsideTheClosureIsStoredByTheRetry(): void
    {
        $this->insert('old');
        $id = (int)$this->connection()->lastInsertId();

        $attempts = 0;
        $this->tx_service->transaction(function () use (&$attempts, $id) {
            $attempts++;
            $this->em()->find(TxTestItem::class, $id)->setLabel('new');
            if ($attempts === 1)
                throw new TestRetryableException('Deadlock found when trying to get lock');
        });

        $this->assertSame(2, $attempts);
        $this->assertEquals(['new'], $this->committedLabels());
    }

    public function testTransactionStartedByACommitListenerRunsOnItsOwn(): void
    {
        // doctrine/dbal 3 tells its onTransactionCommit listeners once the COMMIT succeeded, with no transaction open
        $listener = new class($this->tx_service, fn() => $this->insert('from the commit listener')) {
            private bool $done = false;

            public function __construct(private DoctrineTransactionService $tx_service, private Closure $work)
            {
            }

            public function onTransactionCommit(TransactionCommitEventArgs $args): void
            {
                if ($this->done || $args->getConnection()->getTransactionNestingLevel() !== 0) return;
                $this->done = true;
                $this->tx_service->transaction($this->work);
            }
        };
        $this->connection()->getEventManager()->addEventListener(Events::onTransactionCommit, $listener);

        $ex = $this->thrownBy(fn() => $this->tx_service->transaction(function () {
            $this->insert('outer');
        }));

        $this->assertNull($ex, 'a committed transaction must not fail because a commit listener ran one of its own');
        $this->assertEquals(['outer', 'from the commit listener'], $this->committedLabels());
    }

    public function testBeginThatFailsAfterOpeningTheTransactionLeavesNoneOpen(): void
    {
        $this->failTheBeginAtLevel(1);

        $ex = $this->thrownBy(fn() => $this->tx_service->transaction(function () {
            $this->insert('never');
        }));

        $this->assertNotNull($ex, 'the begin failure must reach the caller');
        $this->assertSame('the begin listener failed', $ex->getMessage());
        $this->assertFalse($this->connection()->isTransactionActive(), 'the transaction the begin opened must be rolled back');

        // with a transaction left open this call would be a nested one, which commits nothing
        $this->tx_service->transaction(function () {
            $this->insert('next');
        });
        $this->assertEquals(['next'], $this->committedLabels());
    }

    public function testNestedBeginThatFailsRollsBackTheWholeUnitOfWork(): void
    {
        $this->failTheBeginAtLevel(2);

        $ex = $this->thrownBy(fn() => $this->tx_service->transaction(function () {
            $this->insert('outer');
            $this->tx_service->transaction(function () {
                $this->insert('nested');
            });
        }));

        $this->assertNotNull($ex, 'the begin failure must reach the caller');
        $this->assertSame('the begin listener failed', $ex->getMessage());
        $this->assertFalse($this->connection()->isTransactionActive(), 'the outermost transaction must be rolled back');
        $this->assertSame([], $this->committedLabels());
    }

    public function testIsolationLevelIsSetForTheTransaction(): void
    {
        $this->requireMySQL();
        $level = fn() => $this->connection()->fetchOne('SELECT @@transaction_isolation');

        $this->assertSame('READ-COMMITTED', $this->tx_service->transaction($level));
        $this->assertSame('REPEATABLE-READ', $this->tx_service->transaction($level, TransactionIsolationLevel::REPEATABLE_READ));
    }
}

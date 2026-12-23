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
use Doctrine\DBAL\Exception\DeadlockException;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events as OrmEvents;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\AssertionFailedError;
use services\utils\AmbiguousCommitException;
use services\utils\DoctrineTransactionService;
use Tests\TestCase;
use Tests\Transactions\Entities\TxTestItem;

/**
 * DoctrineTransactionService against a real MySQL deadlock (error 1213), caught by a callback that goes on. A
 * simulated RetryableException cannot stand for it: MySQL rolls the whole transaction back on a deadlock while
 * doctrine/dbal still counts it as open, so a flush made after it stores its rows at once, outside any transaction.
 * The deadlock needs a second client that waits at the same time, a process of its own: deadlock_second_client.php.
 * MySQL only: skipped unless TX_TEST_MYSQL_HOST is set.
 */
final class DoctrineTransactionServiceDeadlockTest extends TestCase
{
    private const Table = 'tx_test_item';

    /**
     * No wait of these tests lasts longer, in seconds.
     */
    private const MaxWait = 10;

    private ?TestManagerRegistry $registry = null;

    private DoctrineTransactionService $tx_service;

    private int $first_id;

    private int $second_id;

    /**
     * @var resource|null the process of the second client
     */
    private $second_client = null;

    /**
     * @var resource|null what the second client prints
     */
    private $second_client_output = null;

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new TestManagerRegistry(TestManagerRegistry::connectionParams(''));
        if (!$this->registry->isMySQL()) {
            $this->markTestSkipped('needs MySQL: set TX_TEST_MYSQL_HOST');
        }
        $this->tx_service = new DoctrineTransactionService($this->registry, TestManagerRegistry::Name);
        // should a client of an earlier run still hold the table
        $this->connection()->executeStatement(sprintf('SET SESSION lock_wait_timeout = %d', self::MaxWait));
        $metadata = [$this->em()->getClassMetadata(TxTestItem::class)];
        $schema_tool = new SchemaTool($this->em());
        $schema_tool->dropSchema($metadata);
        $schema_tool->createSchema($metadata);

        // the two rows of the unit of work: the test locks the first one, the second client the second one
        $this->first_id = $this->insert('first');
        $this->second_id = $this->insert('second');
        // rows after them, which only the second client changes: see deadlock_second_client.php
        for ($i = 1; $i <= 10; $i++) {
            $this->insert(sprintf('filler %d', $i));
        }
    }

    protected function tearDown(): void
    {
        $this->stopSecondClient();
        if ($this->registry !== null && $this->registry->isMySQL()) {
            $this->connection()->close();
            $this->dropTable();
        }
        parent::tearDown();
    }

    private function em(): EntityManagerInterface
    {
        // always the live one: a retry replaces the manager and its connection
        return $this->registry->getManager(TestManagerRegistry::Name);
    }

    private function connection(): Connection
    {
        return $this->em()->getConnection();
    }

    private function insert(string $label): int
    {
        $this->connection()->insert(self::Table, ['label' => $label]);
        return (int)$this->connection()->lastInsertId();
    }

    /**
     * Committed labels of the unit of work, read by another client of the database.
     */
    private function committedLabels(): array
    {
        $other = $this->registry->newConnection();
        try {
            return $other->fetchFirstColumn(sprintf("SELECT label FROM %s WHERE label NOT LIKE 'filler%%' ORDER BY id", self::Table));
        } finally {
            $other->close();
        }
    }

    /**
     * The table goes with the test. Another client drops it: the connection of the entity manager is whatever the
     * test left behind.
     */
    private function dropTable(): void
    {
        $other = $this->registry->newConnection();
        try {
            $other->executeStatement(sprintf('SET SESSION lock_wait_timeout = %d', self::MaxWait));
            $other->executeStatement(sprintf('DROP TABLE IF EXISTS %s', self::Table));
        } finally {
            $other->close();
        }
    }

    /**
     * Runs the work and returns what it threw, null when it threw nothing. A failed assertion of the work is
     * rethrown.
     */
    private function thrownBy(Closure $work): ?\Throwable
    {
        try {
            $work();
        } catch (AssertionFailedError $ex) {
            throw $ex;
        } catch (\Throwable $ex) {
            return $ex;
        }
        return null;
    }

    /**
     * Starts the second client and returns once it holds the second row and the ones after it.
     */
    private function startSecondClient(): void
    {
        $process = proc_open(
            [PHP_BINARY, __DIR__ . '/deadlock_second_client.php', (string)$this->first_id, (string)$this->second_id, (string)self::MaxWait],
            [1 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($process)) {
            $this->fail('the second client could not be started');
        }
        $this->second_client = $process;
        $this->second_client_output = $pipes[1];

        $line = $this->nextLineOfSecondClient();
        if ($line !== 'locked') {
            $this->fail(sprintf('the second client did not lock its rows: %s', $line));
        }
    }

    /**
     * The next line the second client prints: "locked", then "done", or "failed: <message>".
     */
    private function nextLineOfSecondClient(): string
    {
        $read = [$this->second_client_output];
        $write = $except = null;
        if (stream_select($read, $write, $except, self::MaxWait) > 0) {
            $line = fgets($this->second_client_output);
            if ($line !== false) {
                return trim($line);
            }
            $this->fail('the second client ended without printing its next line');
        }
        $this->fail(sprintf('the second client printed nothing for %d seconds', self::MaxWait));
    }

    /**
     * Ends the second client if it is still there. It ends by itself once it printed "done", and it waits for a row
     * lock for MaxWait seconds at most.
     */
    private function stopSecondClient(): void
    {
        if ($this->second_client === null) {
            return;
        }
        $deadline = microtime(true) + self::MaxWait;
        while (proc_get_status($this->second_client)['running'] && microtime(true) < $deadline) {
            usleep(20000);
        }
        if (proc_get_status($this->second_client)['running']) {
            proc_terminate($this->second_client, 9);
        }
        fclose($this->second_client_output);
        proc_close($this->second_client);
        $this->second_client = null;
        $this->second_client_output = null;
    }

    /**
     * The scenario took place: the callback caught one deadlock, and the second client, which MySQL did not roll
     * back, got the first row and ended.
     */
    private function assertOneDeadlockWasCaught(int $deadlocks, ?\Throwable $thrown): void
    {
        $this->assertSame(1, $deadlocks, sprintf(
            'the callback should have caught one deadlock; thrown to the caller: %s',
            $thrown === null ? 'nothing' : sprintf('%s: %s', get_class($thrown), $thrown->getMessage())
        ));
        $this->assertSame('done', $this->nextLineOfSecondClient());
    }

    /**
     * The unit of work: lock the first row and change it, lock the second row and change it, add a row. The
     * changes are made on the entities, so the flush of the service is what writes them.
     * On the first attempt the second client makes the lock of the second row fail with a deadlock: MySQL rolls
     * this transaction back, which releases the first row too.
     * Nothing waits to see the second client blocked. Once it printed "locked" each of the two holds the row the
     * other one asks for next, so the later of the two requests closes the cycle whichever it is, and MySQL rolls
     * back the lighter of the two transactions, this one. Do not bring a loop on information_schema.innodb_trx back
     * for it: MySQL answers that table from a cache which it refreshes only after 100 ms without a read, so a loop
     * that reads it more often gets its first answer again and again.
     */
    private function changeBothRows(int $attempt): void
    {
        // the wait for a row lock is bounded on both sides
        $this->connection()->executeStatement(sprintf('SET SESSION innodb_lock_wait_timeout = %d', self::MaxWait));
        try {
            $first = $this->em()->find(TxTestItem::class, $this->first_id, LockMode::PESSIMISTIC_WRITE);
            $first->setLabel('first changed');
            if ($attempt === 1) {
                $this->startSecondClient();
            }
            $second = $this->em()->find(TxTestItem::class, $this->second_id, LockMode::PESSIMISTIC_WRITE);
            $second->setLabel('second changed');
        } catch (LockWaitTimeoutException $ex) {
            // a failed assertion instead: the service would run the callback again, and wait as long each time
            $this->fail(sprintf(
                'attempt %d: a row lock was not granted in %d seconds, the second client still holds the row',
                $attempt,
                self::MaxWait
            ));
        }
        $this->em()->persist(new TxTestItem('added'));
    }

    /**
     * An ORM onFlush listener of the application, registered before the call, so it runs before the one of the
     * service. During the next flush it asks for the lock of the second row, which the second client holds by then,
     * and catches the deadlock: a listener that queries and catches every exception.
     */
    private function lockTheSecondRowOnTheNextFlush(int &$deadlocks): void
    {
        $work = function () use (&$deadlocks) {
            $this->startSecondClient();
            try {
                $this->connection()->fetchOne(
                    sprintf('SELECT id FROM %s WHERE id = ? FOR UPDATE', self::Table),
                    [$this->second_id]
                );
            } catch (DeadlockException $ex) {
                $deadlocks++;
            } catch (LockWaitTimeoutException $ex) {
                $this->fail(sprintf(
                    'the lock of the second row was not granted in %d seconds, the second client still holds it',
                    self::MaxWait
                ));
            }
        };
        $listener = new class($work) {
            public function __construct(private ?Closure $work)
            {
            }

            public function onFlush($args): void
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

    public function testDeadlockCaughtByTheRootCallbackRetriesTheWholeUnitOfWork(): void
    {
        $attempts = 0;
        $deadlocks = 0;

        $thrown = $this->thrownBy(function () use (&$attempts, &$deadlocks) {
            $this->tx_service->transaction(function () use (&$attempts, &$deadlocks) {
                $attempts++;
                try {
                    $this->changeBothRows($attempts);
                } catch (DeadlockException $ex) {
                    // a callback that catches every exception, and returns
                    $deadlocks++;
                }
            });
        });

        $this->assertOneDeadlockWasCaught($deadlocks, $thrown);
        // without the retry "first changed" is stored alone, by the flush of the outermost call
        $this->assertEquals(['first changed', 'second changed', 'added'], $this->committedLabels());
        $this->assertNull($thrown);
        $this->assertSame(2, $attempts);
    }

    public function testDeadlockInANestedCallCaughtByTheOuterCallbackStoresNothing(): void
    {
        $attempts = 0;
        $deadlocks = 0;

        $thrown = $this->thrownBy(function () use (&$attempts, &$deadlocks) {
            $this->tx_service->transaction(function () use (&$attempts, &$deadlocks) {
                $attempts++;
                try {
                    $this->tx_service->transaction(function () use ($attempts) {
                        $this->changeBothRows($attempts);
                    });
                } catch (DeadlockException $ex) {
                    // a caller in between that catches the failure of the nested call, and goes on
                    $deadlocks++;
                }
                $this->em()->persist(new TxTestItem('outer after'));
            });
        });

        $this->assertOneDeadlockWasCaught($deadlocks, $thrown);
        // without the check before the flush "first changed" and "outer after" are stored, by the outermost flush
        $this->assertEquals(['first', 'second'], $this->committedLabels());

        $this->assertNotNull($thrown, 'the outermost call should have failed');
        $this->assertNotInstanceOf(AmbiguousCommitException::class, $thrown);
        $this->assertStringContainsString('rollback-only', $thrown->getMessage());
        // a failure of a nested call that was caught is not retried
        $this->assertSame(1, $attempts);

        // the connection is usable and no transaction is left open
        $this->tx_service->transaction(function () {
            $this->em()->persist(new TxTestItem('next'));
        });
        $this->assertEquals(['first', 'second', 'next'], $this->committedLabels());
    }

    public function testDeadlockCaughtByANestedCallbackRetriesTheWholeUnitOfWork(): void
    {
        $attempts = 0;
        $deadlocks = 0;

        $thrown = $this->thrownBy(function () use (&$attempts, &$deadlocks) {
            $this->tx_service->transaction(function () use (&$attempts, &$deadlocks) {
                $attempts++;
                $this->em()->persist(new TxTestItem(sprintf('outer %d', $attempts)));
                $this->tx_service->transaction(function () use ($attempts, &$deadlocks) {
                    try {
                        $this->changeBothRows($attempts);
                    } catch (DeadlockException $ex) {
                        // the nested callback catches every exception, and returns
                        $deadlocks++;
                    }
                });
            });
        });

        $this->assertOneDeadlockWasCaught($deadlocks, $thrown);
        // without the retry "outer 1" and "first changed" are stored, by the flush of the nested call
        $this->assertEquals(['first changed', 'second changed', 'outer 2', 'added'], $this->committedLabels());
        $this->assertNull($thrown);
        $this->assertSame(2, $attempts);
    }

    public function testDeadlockCaughtByAnOnFlushListenerRetriesTheWholeUnitOfWork(): void
    {
        $attempts = 0;
        $deadlocks = 0;
        $this->lockTheSecondRowOnTheNextFlush($deadlocks);

        $thrown = $this->thrownBy(function () use (&$attempts) {
            $this->tx_service->transaction(function () use (&$attempts) {
                $attempts++;
                // the wait for a row lock is bounded on both sides
                $this->connection()->executeStatement(sprintf('SET SESSION innodb_lock_wait_timeout = %d', self::MaxWait));
                // written at once, inside the transaction: it keeps the first row locked until the commit
                $this->connection()->update(self::Table, ['label' => 'first changed'], ['id' => $this->first_id]);
                $this->em()->persist(new TxTestItem('added'));
            });
        });

        $this->assertOneDeadlockWasCaught($deadlocks, $thrown);
        // without the check of the listener of the service the flush goes on: "added" is stored alone, and the
        // change of the first row, which MySQL rolled back, is lost
        $this->assertEquals(['first changed', 'second', 'added'], $this->committedLabels());
        $this->assertNull($thrown);
        $this->assertSame(2, $attempts);
    }

    public function testFlushOfTheCallbackAfterACaughtDeadlockStoresNothingAndTheUnitOfWorkIsRetried(): void
    {
        $attempts = 0;
        $deadlocks = 0;

        $thrown = $this->thrownBy(function () use (&$attempts, &$deadlocks) {
            $this->tx_service->transaction(function () use (&$attempts, &$deadlocks) {
                $attempts++;
                try {
                    $this->changeBothRows($attempts);
                } catch (DeadlockException $ex) {
                    // a callback that catches the deadlock and writes what it has
                    $deadlocks++;
                    $this->em()->persist(new TxTestItem(sprintf('after the deadlock %d', $attempts)));
                    $this->em()->flush();
                }
            });
        });

        $this->assertOneDeadlockWasCaught($deadlocks, $thrown);
        // without the check of the listener of the service that flush stores "first changed" and
        // "after the deadlock 1" at once, outside any transaction, and the retry does not undo them
        $this->assertEquals(['first changed', 'second changed', 'added'], $this->committedLabels());
        $this->assertNull($thrown);
        $this->assertSame(2, $attempts);
    }
}

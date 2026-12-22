<?php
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

/**
 * The second client of DoctrineTransactionServiceDeadlockTest, which runs it as a process of its own: a deadlock
 * needs two clients that wait for each other at the same time.
 *
 *   php deadlock_second_client.php <id of the row the test holds> <first id of the rows this client locks>
 *       <seconds it waits for a row lock, at most>
 *
 * It changes every row from the second id on, prints "locked <its connection id>" and asks for the row the test
 * holds. Those changes make its transaction the heavier one, and MySQL rolls back the lighter transaction of a
 * deadlock: the one of the test. This client then gets the row, rolls its own changes back and prints "done".
 * A failure is printed as "failed: <message>".
 */

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\TransactionIsolationLevel;
use Tests\Transactions\TestManagerRegistry;

// the test reads the standard output line by line: nothing else goes there
ini_set('display_errors', 'stderr');

require __DIR__ . '/../../vendor/autoload.php';

$held_id = (int)($argv[1] ?? 0);
$from_id = (int)($argv[2] ?? 0);
$max_wait = (int)($argv[3] ?? 10);

try {
    $connection = DriverManager::getConnection(TestManagerRegistry::connectionParams(''));
    // a wait that no deadlock ends must not outlive the test
    $connection->executeStatement(sprintf('SET SESSION innodb_lock_wait_timeout = %d', $max_wait));
    // row locks only, as the transactions of the service
    $connection->setTransactionIsolation(TransactionIsolationLevel::READ_COMMITTED);
    $connection->beginTransaction();
    $connection->executeStatement("UPDATE tx_test_item SET label = CONCAT(label, ' *') WHERE id >= ?", [$from_id]);
    fwrite(STDOUT, sprintf("locked %d\n", $connection->fetchOne('SELECT CONNECTION_ID()')));
    $connection->fetchOne('SELECT id FROM tx_test_item WHERE id = ? FOR UPDATE', [$held_id]);
    $connection->rollBack();
    fwrite(STDOUT, "done\n");
} catch (Throwable $ex) {
    fwrite(STDOUT, sprintf("failed: %s\n", $ex->getMessage()));
    exit(1);
}

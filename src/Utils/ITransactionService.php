<?php namespace libs\utils;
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
use Doctrine\DBAL\TransactionIsolationLevel;

/**
 * Interface ITransactionService
 * @package libs\utils
 */
interface ITransactionService
{
    /**
     * Runs a Closure within a transaction and returns what it returns.
     *
     * A call made while a transaction is already open runs inside it, on a DBAL nesting level: only the
     * outermost call commits, or rolls back, the whole unit of work.
     *
     * The Closure can run more than once: after a failure that is retried, the outermost call runs it again
     * as a whole, on a new entity manager. Load the entities it changes inside the Closure (by id): an entity
     * loaded outside it belongs to the entity manager the retry discarded, so the second run changes an
     * object the new one does not know, nothing is written and the call returns with no error. For the same
     * reason the Closure must not have effects that cannot run twice; those go in afterCommit().
     *
     * Do not run a statement that MySQL commits implicitly inside the Closure (a DDL statement, or TRUNCATE
     * even on a temporary table): the service cannot tell it from a deadlock rollback, runs the Closure
     * again up to MaxRetries times and stores what was written before that statement once per attempt. Use
     * DELETE FROM to empty a temporary table.
     *
     * @param Closure $callback receives this service; can run more than once
     * @param int|TransactionIsolationLevel $isolationLevel isolation level of the outermost transaction, a
     *        TransactionIsolationLevel constant of the installed doctrine/dbal (an int on 3.x, an enum case on 4.x);
     *        ignored by a call made inside an open transaction
     * @return mixed
     *
     * @throws \Throwable
     */
    public function transaction(
        Closure $callback,
        int|TransactionIsolationLevel $isolationLevel = TransactionIsolationLevel::READ_COMMITTED
    );

    /**
     * Runs a Closure once the outermost active transaction has been committed.
     * If there is no active transaction the Closure runs immediately.
     * If the transaction is rolled back the Closure is discarded.
     * Only transactions run through this service are tracked: do not register a Closure inside a transaction
     * opened directly on the connection.
     *
     * @param Closure $callback
     * @return void
     */
    public function afterCommit(Closure $callback): void;
}

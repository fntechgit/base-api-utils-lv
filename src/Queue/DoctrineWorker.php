<?php namespace Libs\Utils\Queue;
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

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Queue\Factory as QueueManager;
use Illuminate\Queue\Worker as IlluminateWorker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * A queue worker that is safe to use with Doctrine.
 *
 * A worker is one long-lived process and all its jobs share the same entity manager. Left alone, the unit of work
 * keeps every entity a job loaded or persisted until the process hits the php memory limit and dies. Before it
 * reserves each job, this worker makes sure the entity manager is open, the connection is alive and the unit of work
 * is empty.
 *
 * The setup runs before the job is popped: popping a job already counts an attempt (the redis queue increments the
 * attempts of the copy it reserves), so a job put back after a failed setup would lose an attempt it never used, and
 * a job with $tries = 1 would fail on its next pickup without ever running. When the setup fails, nothing is popped
 * and the worker tries again on its next loop, so it is back as soon as the database is.
 */
class DoctrineWorker extends IlluminateWorker
{
    /**
     * @param string $managerName the entity manager the jobs use, as the registry names it
     * @param callable|null $resetScope run before each pop, as queue:work does (scoped instances, resolved facades,
     *                                  shared log context)
     */
    public function __construct(
        QueueManager $manager,
        Dispatcher $events,
        ExceptionHandler $exceptions,
        callable $isDownForMaintenance,
        private readonly ManagerRegistry $registry,
        private readonly string $managerName,
        ?callable $resetScope = null,
    ) {
        parent::__construct($manager, $events, $exceptions, $isDownForMaintenance, $resetScope);
    }

    /**
     * The setups that failed in a row, so a database outage is reported once instead of on every loop.
     */
    private int $failedSetups = 0;

    /**
     * Prepares the entity manager, then pops the next job. When the setup fails nothing is popped and the jobs keep
     * their attempts: the worker returns no job, sleeps --sleep seconds as on an empty queue, and tries the setup again.
     * Only the first failure of a run is reported, the others are logged.
     *
     * @param \Illuminate\Contracts\Queue\Queue $connection
     * @param string $queue
     * @return \Illuminate\Contracts\Queue\Job|null
     */
    protected function getNextJob($connection, $queue)
    {
        try {
            $this->prepareEntityManager();
        } catch (Throwable $exception) {
            $this->failedSetups++;
            if ($this->failedSetups === 1) {
                Log::error(sprintf("DoctrineWorker::getNextJob setup error %s %s", get_class($exception), $exception->getMessage()));
                $this->exceptions->report($exception);
            } else {
                Log::warning(sprintf("DoctrineWorker::getNextJob setup error (%d in a row) %s %s", $this->failedSetups, get_class($exception), $exception->getMessage()));
            }
            return null;
        }

        if ($this->failedSetups > 0) {
            Log::info(sprintf("DoctrineWorker::getNextJob setup works again after %d failures", $this->failedSetups));
            $this->failedSetups = 0;
        }

        return parent::getNextJob($connection, $queue);
    }

    /**
     * @param \Illuminate\Contracts\Queue\Job $job
     * @param string $connectionName
     */
    protected function runJob($job, $connectionName, WorkerOptions $options)
    {
        try {
            // only the job name: the payload of a job can carry personal data (emails, one time codes)
            Log::debug(sprintf("DoctrineWorker::runJob %s connectionName %s", $job->resolveName(), $connectionName));
        } catch (Throwable) {
            // the payload names no job: the parent worker reports it and fails or releases the job
        }

        return parent::runJob($job, $connectionName, $options);
    }

    /**
     * Leaves the entity manager open, connected and without managed entities.
     */
    protected function prepareEntityManager(): void
    {
        $em = $this->getEntityManager();
        $this->ensureDatabaseConnectionIsOpen($em->getConnection());
        // nothing must persist between two jobs
        $em->clear();
    }

    private function getEntityManager(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = $this->registry->getManager($this->managerName);

        if (!$em->isOpen()) {
            Log::warning("DoctrineWorker::getEntityManager entity manager is closed, opening a new one");
            /** @var EntityManagerInterface $em */
            $em = $this->registry->resetManager($this->managerName);
        }

        return $em;
    }

    /**
     * mysql closes an idle connection after wait_timeout and a worker is meant to run for days: ping it before each
     * job and reconnect, otherwise the next query fails with "MySQL server has gone away". The new connection is pinged
     * too: a server that accepts the connection and refuses its queries must not count as a working setup.
     */
    private function ensureDatabaseConnectionIsOpen(Connection $con): void
    {
        try {
            $con->executeQuery($con->getDatabasePlatform()->getDummySelectSQL());
        } catch (Throwable $ex) {
            Log::warning(sprintf("DoctrineWorker::ensureDatabaseConnectionIsOpen ping failed %s, reconnecting", $ex->getMessage()));
            $con->close();
            // the ping opens a new connection and proves that it answers
            $con->executeQuery($con->getDatabasePlatform()->getDummySelectSQL());
        }
    }
}

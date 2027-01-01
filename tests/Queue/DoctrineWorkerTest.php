<?php namespace Tests\Queue;

use Doctrine\DBAL\Exception\DriverException;
use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Queue\Worker;
use Illuminate\Queue\WorkerOptions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Libs\Utils\Queue\DoctrineWorker;
use Libs\Utils\Queue\DoctrineWorkerServiceProvider;
use Mockery;
use RuntimeException;
use Tests\TestCase;
use Tests\Transactions\Entities\TxTestItem;
use Tests\Transactions\TestManagerRegistry;

/**
 * The worker runs jobs from a database queue, which counts attempts as the redis queue does: popping a job reserves
 * it and increments its attempts.
 */
final class DoctrineWorkerTest extends TestCase
{
    private const QueueConnection = 'database';
    private const DbConnection = 'queue_test';

    private TestManagerRegistry $registry;

    protected function getPackageProviders($app): array
    {
        return [DoctrineWorkerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $config = $app['config'];
        $config->set('database.connections.' . self::DbConnection, [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
        $config->set('queue.default', self::QueueConnection);
        $config->set('queue.connections.' . self::QueueConnection, [
            'driver' => 'database',
            'connection' => self::DbConnection,
            'table' => 'jobs',
            'queue' => 'default',
            'retry_after' => 90,
            'after_commit' => false,
        ]);
        $config->set('queue.failed', [
            'driver' => 'database-uuids',
            'database' => self::DbConnection,
            'table' => 'failed_jobs',
        ]);
        $config->set(DoctrineWorkerServiceProvider::ManagerConfigKey, TestManagerRegistry::Name);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->registry = new TestManagerRegistry(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->app->instance(ManagerRegistry::class, $this->registry);

        // the tables of Laravel's queue migrations
        $schema = $this->app['db']->connection(self::DbConnection)->getSchemaBuilder();
        $schema->create('jobs', function (Blueprint $table) {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
        $schema->create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });

        RecordingJob::reset();
        ScopedStateJob::$countsWhenRun = [];
    }

    private function push(object $job): void
    {
        $this->app['queue']->connection(self::QueueConnection)->push($job);
    }

    private function jobs(): array
    {
        return $this->app['db']->connection(self::DbConnection)->table('jobs')->get()->all();
    }

    private function failedJobs(): int
    {
        return $this->app['db']->connection(self::DbConnection)->table('failed_jobs')->count();
    }

    private function workerOptions(): WorkerOptions
    {
        $options = new WorkerOptions();
        $options->sleep = 0;
        $options->timeout = 0;
        $options->memory = 1024;
        // a worker that never stops would end the test here instead of hanging it
        $options->maxTime = 10;
        return $options;
    }

    /**
     * A worker whose setup fails on the given tries, as when the database is down, and works on the others. It
     * counts how many times it tried.
     *
     * @param int[] $failingSetups the tries that fail, counted from 1
     */
    private function workerWhoseSetupFailsOn(array $failingSetups): DoctrineWorker
    {
        $worker = new class(
            $this->app['queue'],
            $this->app['events'],
            $this->app[ExceptionHandler::class],
            fn(): bool => false,
            $this->registry,
            TestManagerRegistry::Name
        ) extends DoctrineWorker {
            public int $setups = 0;
            /** @var int[] */
            public array $failingSetups = [];

            protected function prepareEntityManager(): void
            {
                $this->setups++;
                if (in_array($this->setups, $this->failingSetups, true)) {
                    throw new RuntimeException('entity manager is not usable');
                }
                parent::prepareEntityManager();
            }
        };
        $worker->failingSetups = $failingSetups;
        return $worker;
    }

    /**
     * Runs doctrine:queue:work until it ran the given number of jobs. The command writes the jobs that fail to the
     * failed_jobs table, which the worker alone does not.
     */
    private function work(int $jobs): int
    {
        return Artisan::call('doctrine:queue:work', [
            'connection' => self::QueueConnection,
            '--max-jobs' => $jobs,
            '--sleep' => 0,
            '--timeout' => 0,
            '--memory' => 1024,
            // a worker that never stops would end the test here instead of hanging it
            '--max-time' => 10,
        ]);
    }

    /**
     * A database that drops the connections it opened and refuses new ones when the test says so. The connection
     * starts open, as it is in a worker that already ran a job.
     */
    private function droppableDatabase(): DroppableConnections
    {
        $server = new DroppableConnections();
        $this->registry = new TestManagerRegistry(['driver' => 'pdo_sqlite', 'memory' => true], [$server]);
        $this->app->instance(ManagerRegistry::class, $this->registry);
        $this->registry->getManager(TestManagerRegistry::Name)->getConnection()->executeQuery('SELECT 1');
        return $server;
    }

    public function testReconnectsBeforeTheJobWhenTheDatabaseDroppedTheConnection(): void
    {
        $server = $this->droppableDatabase();
        $server->dropOpenConnections();
        $this->push(new RecordingJob());

        $this->app->make(DoctrineWorker::class)->runNextJob(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertSame(1, RecordingJob::$runs);
        $this->assertTrue(RecordingJob::$databaseAnsweredWhenRun, 'the job must run on a live connection');
        $this->assertSame(2, $server->connects, 'the worker must open a new connection');
        $this->assertSame([], $this->jobs());
    }

    public function testKeepsTheJobPendingWhileTheDatabaseRefusesToReconnectAndRunsItOnceItIsBack(): void
    {
        Exceptions::fake();
        $server = $this->droppableDatabase();
        $server->dropOpenConnections();
        // the reconnect of the first loop, then the ping and the reconnect of the second: the third loop connects
        $server->refusals = 3;
        $this->push(new RecordingJob());

        $status = $this->work(1);

        $this->assertSame(0, $status);
        $this->assertSame(0, $server->refusals, 'the worker must keep trying to connect');
        $this->assertSame(1, RecordingJob::$runs);
        $this->assertSame(1, RecordingJob::$attemptsWhenRun, 'the job must run on its first attempt');
        $this->assertTrue(RecordingJob::$databaseAnsweredWhenRun, 'the job must run on a live connection');
        $this->assertSame(0, $this->failedJobs());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn(DriverException $e) => str_contains($e->getMessage(), 'Connection refused'));
    }

    public function testDoesNotReserveAJobOnANewConnectionThatRefusesQueries(): void
    {
        Exceptions::fake();
        $server = $this->droppableDatabase();
        $server->dropOpenConnections();
        // the database accepts the reconnect of the first loop and refuses its queries
        $server->unusable = 1;
        $this->push(new RecordingJob());

        $status = $this->work(1);

        $this->assertSame(0, $status);
        $this->assertSame(0, $server->unusable, 'the worker must reconnect');
        $this->assertSame(1, RecordingJob::$runs);
        $this->assertSame(1, RecordingJob::$attemptsWhenRun, 'the job must run on its first attempt');
        $this->assertTrue(RecordingJob::$databaseAnsweredWhenRun, 'the job must run on a live connection');
        $this->assertSame(0, $this->failedJobs());
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn(DriverException $e) => str_contains($e->getMessage(), 'MySQL server has gone away'));
    }

    public function testDoesNotReserveAJobWhileTheSetupFailsAndRunsItOnItsFirstAttemptOnceTheSetupWorks(): void
    {
        Exceptions::fake();
        $this->push(new RecordingJob());
        $worker = $this->workerWhoseSetupFailsOn([1, 2]);

        $worker->runNextJob(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertFalse($worker->shouldQuit, 'a failed setup must not stop the worker');
        $this->assertSame(0, RecordingJob::$runs);
        $jobs = $this->jobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(0, (int)$jobs[0]->attempts, 'the job must keep its attempts');
        $this->assertNull($jobs[0]->reserved_at, 'the job must not be reserved');

        // the same worker, through the command
        $this->app->instance(DoctrineWorker::class, $worker);
        $status = $this->work(1);

        $this->assertSame(0, $status);
        $this->assertSame(3, $worker->setups, 'the worker must try the setup again until it works');
        $this->assertSame(1, RecordingJob::$runs);
        $this->assertSame(1, RecordingJob::$attemptsWhenRun, 'the job must run on its first attempt');
        $this->assertSame([], $this->jobs());
        $this->assertSame(0, $this->failedJobs(), 'the job must not be marked as failed');
        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(fn(RuntimeException $e) => $e->getMessage() === 'entity manager is not usable');
    }

    public function testReportsTheFirstFailedSetupOfEachRunAndLogsTheOthers(): void
    {
        Exceptions::fake();
        Log::spy();
        $this->push(new RecordingJob());
        $this->push(new RecordingJob());
        // a run of two failures, the first job, a run of one failure, the second job
        $worker = $this->workerWhoseSetupFailsOn([1, 2, 4]);
        $options = $this->workerOptions();
        $options->maxJobs = 2;

        $status = $worker->daemon(self::QueueConnection, 'default', $options);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertSame(5, $worker->setups);
        $this->assertSame(2, RecordingJob::$runs);
        Exceptions::assertReportedCount(2);
        $setupError = fn(string $message) => str_contains($message, 'DoctrineWorker::getNextJob setup error');
        Log::shouldHaveReceived('error')->withArgs($setupError)->twice();
        Log::shouldHaveReceived('warning')->withArgs($setupError)->once();
    }

    public function testEmptiesTheUnitOfWorkBeforeTheJobRuns(): void
    {
        // registers an entity in the identity map without a query
        $this->registry->getManager(TestManagerRegistry::Name)->getReference(TxTestItem::class, 42);
        $this->push(new RecordingJob());

        $this->app->make(DoctrineWorker::class)->runNextJob(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertSame(1, RecordingJob::$runs);
        $this->assertSame(0, RecordingJob::$managedEntitiesWhenRun);
    }

    public function testOpensANewEntityManagerWhenAFailedTransactionClosedIt(): void
    {
        $closed = $this->registry->getManager(TestManagerRegistry::Name);
        $closed->close();
        $this->push(new RecordingJob());

        $this->app->make(DoctrineWorker::class)->runNextJob(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertSame(1, RecordingJob::$runs);
        $this->assertTrue(RecordingJob::$entityManagerOpenWhenRun);
        $this->assertNotSame($closed, $this->registry->getManager(TestManagerRegistry::Name));
    }

    public function testResetsTheScopedInstancesBetweenJobsAsQueueWorkDoes(): void
    {
        $this->app->scoped(ScopedCounter::class, fn() => new ScopedCounter());
        $this->push(new ScopedStateJob());
        $this->push(new ScopedStateJob());
        $options = $this->workerOptions();
        $options->stopWhenEmpty = true;

        $status = $this->app->make(DoctrineWorker::class)->daemon(self::QueueConnection, 'default', $options);

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertSame([1, 1], ScopedStateJob::$countsWhenRun, 'each job must get its own scoped instance');
    }

    public function testDoesNotWriteThePayloadOfTheJobInTheLogs(): void
    {
        Log::spy();
        $this->push(new RecordingJob('one-time-code-424242'));

        $this->app->make(DoctrineWorker::class)->runNextJob(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertSame(1, RecordingJob::$runs);
        Log::shouldHaveReceived('debug')
            ->withArgs(fn(string $message) => str_contains($message, 'DoctrineWorker::runJob ' . RecordingJob::class))
            ->once();
        $carriesTheSecret = Mockery::on(fn($message) => is_string($message) && str_contains($message, 'one-time-code-424242'));
        foreach (['debug', 'info', 'warning', 'error'] as $level) {
            Log::shouldNotHaveReceived($level, [$carriesTheSecret]);
        }
    }

    public function testKeepsRunningWhenThePayloadNamesNoJob(): void
    {
        Exceptions::fake();
        // a message that names no job, as summit-api's MQ jobs give for an unknown routing key, ahead of a good one
        $this->app['queue']->connection(self::QueueConnection)->pushRaw('{}');
        $this->push(new RecordingJob());

        $status = $this->work(2);

        $this->assertSame(0, $status);
        $this->assertSame(1, RecordingJob::$runs, 'the job behind the bad message must run');
        $this->assertSame([], $this->jobs(), 'the bad message must not stay in the queue');
    }

    public function testTheCommandKeepsTheOptionsOfQueueWork(): void
    {
        $status = Artisan::call('help', ['command_name' => 'doctrine:queue:work']);

        $this->assertSame(0, $status);
        $help = Artisan::output();
        foreach (['--queue', '--once', '--stop-when-empty', '--tries', '--max-time', '--sleep'] as $option) {
            $this->assertStringContainsString($option, $help);
        }
    }

    public function testTheWorkerNeedsTheNameOfTheEntityManager(): void
    {
        $this->app['config']->set(DoctrineWorkerServiceProvider::ManagerConfigKey, null);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(DoctrineWorkerServiceProvider::ManagerConfigKey);

        $this->app->make(DoctrineWorker::class);
    }

    public function testTheWorkerRefusesAnEntityManagerTheRegistryDoesNotHave(): void
    {
        $this->app['config']->set(DoctrineWorkerServiceProvider::ManagerConfigKey, 'modle');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(DoctrineWorkerServiceProvider::ManagerConfigKey . ' names the entity manager modle');

        $this->app->make(DoctrineWorker::class);
    }
}

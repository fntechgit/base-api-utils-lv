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
     * A worker whose setup fails, as when the database is down: counts how many times it tried.
     */
    private function workerWithAFailingSetup(): DoctrineWorker
    {
        return new class(
            $this->app['queue'],
            $this->app['events'],
            $this->app[ExceptionHandler::class],
            fn(): bool => false,
            $this->registry,
            TestManagerRegistry::Name
        ) extends DoctrineWorker {
            public int $setups = 0;

            protected function prepareEntityManager(): void
            {
                $this->setups++;
                throw new RuntimeException('entity manager is not usable');
            }
        };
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

    public function testStopsWithoutReservingAJobWhenTheDatabaseRefusesToReconnect(): void
    {
        Exceptions::fake();
        $server = $this->droppableDatabase();
        $server->dropOpenConnections();
        $server->refuseConnections = true;
        $this->push(new RecordingJob());
        $worker = $this->app->make(DoctrineWorker::class);

        $status = $worker->daemon(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($worker->shouldQuit, 'the worker must stop so it is restarted clean');
        Exceptions::assertReported(fn(DriverException $e) => str_contains($e->getMessage(), 'Connection refused'));
        $this->assertSame(0, RecordingJob::$runs);
        $jobs = $this->jobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(0, (int)$jobs[0]->attempts, 'the job must keep its attempts');
        $this->assertNull($jobs[0]->reserved_at, 'the job must not be reserved');
        $this->assertSame(0, $this->failedJobs());
    }

    public function testDoesNotReserveAJobWhenTheSetupFailsAndRunsItOnceTheSetupWorks(): void
    {
        Exceptions::fake();
        $this->push(new RecordingJob());
        $worker = $this->workerWithAFailingSetup();

        $status = $worker->daemon(self::QueueConnection, 'default', $this->workerOptions());

        $this->assertSame(Worker::EXIT_SUCCESS, $status);
        $this->assertTrue($worker->shouldQuit, 'the worker must stop so it is restarted clean');
        $this->assertSame(1, $worker->setups, 'the worker must stop after the first failed setup');
        Exceptions::assertReported(fn(RuntimeException $e) => $e->getMessage() === 'entity manager is not usable');
        $this->assertSame(0, RecordingJob::$runs);
        $jobs = $this->jobs();
        $this->assertCount(1, $jobs);
        $this->assertSame(0, (int)$jobs[0]->attempts, 'the job must keep its attempts');
        $this->assertNull($jobs[0]->reserved_at, 'the job must not be reserved');

        // through the command, which writes the jobs that fail to the failed_jobs table
        $status = Artisan::call('doctrine:queue:work', [
            'connection' => self::QueueConnection,
            '--once' => true,
            '--sleep' => 0,
            '--timeout' => 0,
            '--memory' => 1024,
        ]);

        $this->assertSame(0, $status);
        $this->assertSame(1, RecordingJob::$runs);
        $this->assertSame([], $this->jobs());
        $this->assertSame(0, $this->failedJobs(), 'the job must not be marked as failed');
    }

    public function testTheCommandStopsWithExitCodeZeroWhenTheSetupFails(): void
    {
        $this->push(new RecordingJob());
        $worker = $this->workerWithAFailingSetup();
        $this->app->instance(DoctrineWorker::class, $worker);

        $status = Artisan::call('doctrine:queue:work', [
            'connection' => self::QueueConnection,
            '--sleep' => 0,
            '--timeout' => 0,
            '--memory' => 1024,
            '--max-time' => 10,
        ]);

        $this->assertSame(0, $status);
        $this->assertSame(1, $worker->setups);
        $this->assertSame(0, RecordingJob::$runs);
        $this->assertSame(0, (int)$this->jobs()[0]->attempts);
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
}

<?php namespace Tests\Queue;

use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Queue\InteractsWithQueue;
use Tests\Transactions\TestManagerRegistry;
use Throwable;

/**
 * A queued job that records what the entity manager looks like when it runs. One try, as openstackid's AddUserAction.
 */
final class RecordingJob implements ShouldQueue
{
    use InteractsWithQueue, Queueable;

    public static int $runs = 0;
    public static ?int $attemptsWhenRun = null;
    public static ?int $managedEntitiesWhenRun = null;
    public static ?bool $entityManagerOpenWhenRun = null;
    public static ?bool $databaseAnsweredWhenRun = null;

    public $tries = 1;

    public function __construct(public string $secret = '')
    {
    }

    public static function reset(): void
    {
        self::$runs = 0;
        self::$attemptsWhenRun = null;
        self::$managedEntitiesWhenRun = null;
        self::$entityManagerOpenWhenRun = null;
        self::$databaseAnsweredWhenRun = null;
    }

    public function handle(ManagerRegistry $registry): void
    {
        self::$runs++;
        self::$attemptsWhenRun = $this->attempts();
        $em =$registry->getManager(TestManagerRegistry::Name);
        self::$entityManagerOpenWhenRun = $em->isOpen();
        self::$managedEntitiesWhenRun = array_sum(array_map('count', $em->getUnitOfWork()->getIdentityMap()));
        $connection = $em->getConnection();
        try {
            $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL());
            self::$databaseAnsweredWhenRun = true;
        } catch (Throwable) {
            self::$databaseAnsweredWhenRun = false;
        }
    }
}

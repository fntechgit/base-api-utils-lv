<?php namespace Tests\Transactions;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\AbstractManagerRegistry;
use Doctrine\Persistence\Proxy;

/**
 * A registry with one entity manager on the test database: MySQL when TX_TEST_MYSQL_HOST is set, a SQLite file
 * otherwise. Resetting the manager builds a new entity manager on a new connection to the same database, as the
 * registry of laravel-doctrine does with the database of an application, so the data survives the reconnection a
 * retry makes.
 */
final class TestManagerRegistry extends AbstractManagerRegistry
{
    public const Name = 'default';

    private ?EntityManager $em = null;

    /**
     * @param array $params connection parameters, see connectionParams()
     * @param string[] $entity_paths the directories of the entities the manager maps
     */
    public function __construct(private readonly array $params, private readonly array $entity_paths = [__DIR__ . '/Entities'])
    {
        // doctrine/persistence 4.0 still takes the proxy interface name, 4.1 dropped it (and ignores the extra argument)
        parent::__construct('test', [self::Name => self::Name], [self::Name => self::Name], self::Name, self::Name, Proxy::class);
    }

    /**
     * @param string $sqlite_path the SQLite file to use when no MySQL server is configured
     */
    public static function connectionParams(string $sqlite_path): array
    {
        $host = getenv('TX_TEST_MYSQL_HOST');
        if ($host === false || $host === '') {
            return ['driver' => 'pdo_sqlite', 'path' => $sqlite_path];
        }
        return [
            'driver' => 'pdo_mysql',
            'host' => $host,
            'port' => (int)(getenv('TX_TEST_MYSQL_PORT') ?: 3306),
            'user' => getenv('TX_TEST_MYSQL_USER') ?: 'root',
            'password' => getenv('TX_TEST_MYSQL_PASSWORD') ?: '',
            'dbname' => getenv('TX_TEST_MYSQL_DATABASE') ?: 'tx_service_test',
            'charset' => 'utf8mb4',
        ];
    }

    public function isMySQL(): bool
    {
        return $this->params['driver'] === 'pdo_mysql';
    }

    /**
     * A connection of its own, outside the entity manager: another client of the same database.
     */
    public function newConnection(): Connection
    {
        return DriverManager::getConnection($this->params);
    }

    protected function getService(string $name): object
    {
        if ($this->em === null) {
            $this->em = $this->build();
        }
        return $this->em;
    }

    protected function resetService(string $name): void
    {
        $this->em = $this->build();
    }

    private function build(): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfiguration($this->entity_paths, true);
        $connection = DriverManager::getConnection($this->params, $config);
        return new EntityManager($connection, $config);
    }
}

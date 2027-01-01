<?php namespace Tests\Queue;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractException;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * A DBAL middleware that plays the database server: it drops the connections it opened, as MySQL drops an idle one
 * after wait_timeout, and refuses the next new ones, as a database that is down does until it is back. It can also
 * accept a connection and refuse its queries, as a database that is starting does.
 */
final class DroppableConnections implements Middleware
{
    public int $connects = 0;
    /** how many of the next connections to refuse */
    public int $refusals = 0;
    /** how many of the next connections to accept and then refuse every query on */
    public int $unusable = 0;

    /** @var list<object> the open connections, each with a public $dropped flag */
    private array $open = [];

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly DroppableConnections $server)
            {
                parent::__construct($driver);
            }

            public function connect(array $params): DriverConnection
            {
                return $this->server->accept(fn(): DriverConnection => parent::connect($params));
            }
        };
    }

    /**
     * @param callable(): DriverConnection $connect
     */
    public function accept(callable $connect): DriverConnection
    {
        $this->connects++;
        if ($this->refusals > 0) {
            $this->refusals--;
            throw self::error('Connection refused');
        }
        $connection = new class($connect()) extends AbstractConnectionMiddleware {
            public bool $dropped = false;

            public function prepare(string $sql): Statement
            {
                $this->failIfDropped();
                return parent::prepare($sql);
            }

            public function query(string $sql): Result
            {
                $this->failIfDropped();
                return parent::query($sql);
            }

            public function exec(string $sql): int
            {
                $this->failIfDropped();
                return parent::exec($sql);
            }

            private function failIfDropped(): void
            {
                if ($this->dropped) {
                    throw DroppableConnections::error('MySQL server has gone away');
                }
            }
        };
        if ($this->unusable > 0) {
            $this->unusable--;
            $connection->dropped = true;
            return $connection;
        }
        $this->open[] = $connection;
        return $connection;
    }

    public function dropOpenConnections(): void
    {
        foreach ($this->open as $connection) {
            $connection->dropped = true;
        }
        $this->open = [];
    }

    public static function error(string $message): AbstractException
    {
        return new class($message) extends AbstractException {
        };
    }
}

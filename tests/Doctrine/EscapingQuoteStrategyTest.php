<?php namespace Tests\Doctrine;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\SyntaxErrorException;
use Doctrine\DBAL\Platforms\OraclePlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Mapping\QuoteStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Libs\Utils\Doctrine\EscapingQuoteStrategy;
use Tests\QuoteFixtures\Customer;
use Tests\QuoteFixtures\Order;
use Tests\TestCase;

/**
 * The fixtures in tests/QuoteFixtures use reserved SQL keywords as table, column, join column and join
 * table names (order, group, limit, index, select).
 */
final class EscapingQuoteStrategyTest extends TestCase
{
    private function entityManager(?QuoteStrategy $strategy): EntityManager
    {
        $config = ORMSetup::createAttributeMetadataConfiguration([dirname(__DIR__) . '/QuoteFixtures'], true);
        if (!is_null($strategy)) {
            $config->setQuoteStrategy($strategy);
        }
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);

        return new EntityManager($connection, $config);
    }

    private function saveAndFindByGroup(EntityManager $em): array
    {
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());

        $alice = new Customer(1, 'Alice');
        $bob = new Customer(2, 'Bob');
        $order = new Order(1, 'g1', 'first', $alice);
        $order->addWatcher($bob);
        $em->persist($alice);
        $em->persist($bob);
        $em->persist($order);
        $em->flush();
        $em->clear();

        return $em->createQueryBuilder()
            ->select('o')
            ->from(Order::class, 'o')
            ->join('o.watchers', 'w')
            ->where('o.group = :group')
            ->andWhere('o.quantity = 1')
            ->setParameter('group', 'g1')
            ->getQuery()
            ->getResult();
    }

    public function testReservedNamesWorkInTheSchemaWritesAndQueries(): void
    {
        $found = $this->saveAndFindByGroup($this->entityManager(new EscapingQuoteStrategy()));

        $this->assertCount(1, $found);
        $this->assertSame('g1', $found[0]->getGroup());
        $this->assertSame(1, $found[0]->getQuantity());
        $this->assertSame('Alice', $found[0]->getCustomer()->getName());
        $this->assertSame('Bob', $found[0]->getWatchers()->first()->getName());
    }

    public function testTheDefaultStrategyFailsOnTheSameFixtures(): void
    {
        // DBAL quotes reserved names when it creates the schema, the ORM writes them unquoted
        $this->expectException(SyntaxErrorException::class);

        $this->saveAndFindByGroup($this->entityManager(null));
    }

    public function testQuotesOnlyReservedNames(): void
    {
        $em = $this->entityManager(new EscapingQuoteStrategy());
        $platform = $em->getConnection()->getDatabasePlatform();
        $order = $em->getClassMetadata(Order::class);
        $strategy = new EscapingQuoteStrategy();

        $this->assertSame('"order"', $strategy->getTableName($order, $platform));
        $this->assertSame('"group"', $strategy->getColumnName('group', $order, $platform));
        $this->assertSame('"limit"', $strategy->getColumnName('quantity', $order, $platform));
        $this->assertSame('name', $strategy->getColumnName('name', $order, $platform));
        $this->assertSame('"index"', $strategy->getJoinColumnName($order->getAssociationMapping('customer')->joinColumns[0], $order, $platform));
        $this->assertSame('"select"', $strategy->getJoinTableName($order->getAssociationMapping('watchers'), $order, $platform));
        $this->assertSame('customer', $strategy->getTableName($em->getClassMetadata(Customer::class), $platform));
    }

    public function testTableNamesKeepTheirSchema(): void
    {
        $strategy = new EscapingQuoteStrategy();
        $platform = new SQLitePlatform();

        $plain = new ClassMetadata(Customer::class);
        $plain->setPrimaryTable(['name' => 'invoice', 'schema' => 'app']);
        $reserved = new ClassMetadata(Customer::class);
        $reserved->setPrimaryTable(['name' => 'order', 'schema' => 'audit']);
        $quoted = new ClassMetadata(Customer::class);
        $quoted->setPrimaryTable(['name' => '`Invoice`', 'schema' => 'app']);

        $this->assertSame('app.invoice', $strategy->getTableName($plain, $platform));
        $this->assertSame('audit."order"', $strategy->getTableName($reserved, $platform));
        $this->assertSame('"app"."Invoice"', $strategy->getTableName($quoted, $platform));
        $this->assertSame(
            'audit."select"',
            $strategy->getJoinTableName(['joinTable' => ['name' => 'select', 'schema' => 'audit']], $plain, $platform)
        );
        // an explicitly quoted join table name does not quote its schema, a reserved schema is still quoted
        $this->assertSame(
            'Audit."InvoiceCustomer"',
            $strategy->getJoinTableName(['joinTable' => ['name' => 'InvoiceCustomer', 'schema' => 'Audit', 'quoted' => true]], $plain, $platform)
        );
        $this->assertSame(
            '"order"."InvoiceCustomer"',
            $strategy->getJoinTableName(['joinTable' => ['name' => 'InvoiceCustomer', 'schema' => 'order', 'quoted' => true]], $plain, $platform)
        );
    }

    public function testASchemaNamedZeroIsKept(): void
    {
        $strategy = new EscapingQuoteStrategy();
        $platform = new SQLitePlatform();
        $class = new ClassMetadata(Customer::class);
        $class->setPrimaryTable(['name' => 'invoice', 'schema' => '0']);

        $this->assertSame('0.invoice', $strategy->getTableName($class, $platform));
        $this->assertSame(
            '0."invoice_customer"',
            $strategy->getJoinTableName(['joinTable' => ['name' => 'invoice_customer', 'schema' => '0', 'quoted' => true]], $class, $platform)
        );
    }

    public function testSequenceNames(): void
    {
        $strategy = new EscapingQuoteStrategy();
        $platform = new SQLitePlatform();
        $class = new ClassMetadata(Customer::class);
        $class->setPrimaryTable(['name' => 'invoice']);

        $this->assertSame('"invoice_seq"', $strategy->getSequenceName(['sequenceName' => 'invoice_seq', 'quoted' => true], $class, $platform));
        $this->assertSame('invoice_seq', $strategy->getSequenceName(['sequenceName' => 'invoice_seq'], $class, $platform));
        $this->assertSame('"order"', $strategy->getSequenceName(['sequenceName' => 'order'], $class, $platform));
        $this->assertSame('"audit"."invoice_seq"', $strategy->getSequenceName(['sequenceName' => 'audit.invoice_seq', 'quoted' => true], $class, $platform));
        $this->assertSame('audit.invoice_seq', $strategy->getSequenceName(['sequenceName' => 'audit.invoice_seq'], $class, $platform));
        $this->assertSame('audit."order"', $strategy->getSequenceName(['sequenceName' => 'audit.order'], $class, $platform));
    }

    public function testColumnAliasIsAPlainIdentifierInThePlatformCasing(): void
    {
        $strategy = new EscapingQuoteStrategy();
        $sqlite = new SQLitePlatform();

        $this->assertSame('name_3', $strategy->getColumnAlias('name', 3, $sqlite));
        $this->assertSame('firstname_1', $strategy->getColumnAlias('first-name', 1, $sqlite));
        $this->assertSame('ClassName_1', $strategy->getColumnAlias('ClassName', 1, $sqlite));
        $this->assertSame('classname_1', $strategy->getColumnAlias('ClassName', 1, new PostgreSQLPlatform()));
        $this->assertSame('CLASSNAME_1', $strategy->getColumnAlias('ClassName', 1, new OraclePlatform()));

        $alias = $strategy->getColumnAlias(str_repeat('a', 100), 7, $sqlite);
        $this->assertSame($sqlite->getMaxIdentifierLength(), strlen($alias));
        $this->assertStringEndsWith('a_7', $alias);
    }
}

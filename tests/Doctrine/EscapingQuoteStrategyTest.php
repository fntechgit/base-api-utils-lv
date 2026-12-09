<?php namespace Tests\Doctrine;

use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\SyntaxErrorException;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\QuoteStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Libs\Utils\Doctrine\EscapingQuoteStrategy;
use Tests\QuoteFixtures\Customer;
use Tests\QuoteFixtures\Order;
use Tests\TestCase;

/**
 * The fixtures in tests/QuoteFixtures use reserved SQL keywords as table, column, join column and join
 * table names (order, group, index, select).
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
            ->setParameter('group', 'g1')
            ->getQuery()
            ->getResult();
    }

    public function testReservedNamesWorkInTheSchemaWritesAndQueries(): void
    {
        $found = $this->saveAndFindByGroup($this->entityManager(new EscapingQuoteStrategy()));

        $this->assertCount(1, $found);
        $this->assertSame('g1', $found[0]->getGroup());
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
        $this->assertSame('name', $strategy->getColumnName('name', $order, $platform));
        $this->assertSame('"index"', $strategy->getJoinColumnName($order->getAssociationMapping('customer')->joinColumns[0], $order, $platform));
        $this->assertSame('"select"', $strategy->getJoinTableName($order->getAssociationMapping('watchers'), $order, $platform));
        $this->assertSame('customer', $strategy->getTableName($em->getClassMetadata(Customer::class), $platform));
    }

    public function testColumnAliasIsAPlainIdentifier(): void
    {
        $strategy = new EscapingQuoteStrategy();
        $platform = new SQLitePlatform();

        $this->assertSame('name_3', $strategy->getColumnAlias('name', 3, $platform));
        $this->assertSame('firstname_1', $strategy->getColumnAlias('first-name', 1, $platform));

        $alias = $strategy->getColumnAlias(str_repeat('a', 100), 7, $platform);
        $this->assertSame($platform->getMaxIdentifierLength(), strlen($alias));
        $this->assertStringEndsWith('a_7', $alias);
    }
}

<?php namespace Tests;

use DateTime;
use DateTimeZone;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\SchemaTool;
use Tests\Fixtures\Invitation;
use Tests\Fixtures\Summit;
use Tests\Fixtures\Tag;

/**
 * Runs the generated DQL against an in-memory SQLite database seeded with:
 *
 *  id | email           | first | last | hash | accepted | created    | summit | tags
 *  1  | john+doe@x.com  | John  | Doe  | abc  | yes      | 2024-01-10 | 1      | vip
 *  2  | jane@x.com      | Jane  | Roe  | null | no       | 2024-02-10 | 2      | staff
 *  3  | bob@y.org       | Bob   | Doe  | zzz  | no       | 2024-03-10 | 1      | vip, staff
 */
abstract class DoctrineTestCase extends TestCase
{
    protected EntityManager $em;

    protected function setUp(): void
    {
        parent::setUp();

        $config = ORMSetup::createAttributeMetadataConfiguration([__DIR__ . '/Fixtures'], true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true], $config);
        $this->em = new EntityManager($connection, $config);

        (new SchemaTool($this->em))->createSchema($this->em->getMetadataFactory()->getAllMetadata());

        $utc = new DateTimeZone('UTC');
        $alpha = new Summit(1, 'Alpha');
        $beta = new Summit(2, 'Beta');
        $vip = new Tag(1, 'vip');
        $staff = new Tag(2, 'staff');

        $rows = [
            $alpha, $beta, $vip, $staff,
            new Invitation(1, 'john+doe@x.com', 'John', 'Doe', 'abc', true, new DateTime('2024-01-10 00:00:00', $utc), $alpha, [$vip]),
            new Invitation(2, 'jane@x.com', 'Jane', 'Roe', null, false, new DateTime('2024-02-10 00:00:00', $utc), $beta, [$staff]),
            new Invitation(3, 'bob@y.org', 'Bob', 'Doe', 'zzz', false, new DateTime('2024-03-10 00:00:00', $utc), $alpha, [$vip, $staff]),
        ];
        foreach ($rows as $row) {
            $this->em->persist($row);
        }
        $this->em->flush();
        $this->em->clear();
    }

    protected function invitations(): QueryBuilder
    {
        return $this->em->createQueryBuilder()->select('e')->from(Invitation::class, 'e');
    }

    /**
     * @return int[] ids in the order the query returned them
     */
    protected function ids(QueryBuilder $query): array
    {
        return array_map(
            static fn(Invitation $invitation): int => $invitation->getId(),
            $query->getQuery()->getResult()
        );
    }
}

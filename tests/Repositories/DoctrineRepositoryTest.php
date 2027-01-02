<?php namespace Tests\Repositories;

use Doctrine\Common\Collections\Criteria;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\TransactionRequiredException;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Libs\Utils\Doctrine\DoctrineRepository;
use models\utils\IBaseRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Repositories\Entities\RepoCompany;
use Tests\Repositories\Entities\RepoMember;
use Tests\Repositories\Entities\RepoTag;
use Tests\TestCase;
use Tests\Transactions\TestManagerRegistry;
use utils\FilterParser;
use utils\OrderParser;
use utils\PagingInfo;

/**
 * DoctrineRepository against a SQLite file (or MySQL, see TestManagerRegistry), through the registry the
 * container gives, as in an application. Seeded data:
 *
 *  id | email          | first | last | company | tags
 *  1  | ana@acme.com   | Ana   | Diaz | Acme    | red, blue
 *  2  | bob@acme.com   | Bob   | Roe  | Acme    | red
 *  3  | cid@globex.com | Cid   | Diaz | Globex  |
 *  4  | dan@x.org      | Dan   | Poe  |         | blue
 */
final class DoctrineRepositoryTest extends TestCase
{
    private string $path;

    private TestManagerRegistry $registry;

    protected function setUp(): void
    {
        parent::setUp();
        $this->path = tempnam(sys_get_temp_dir(), 'repository_test_');
        $this->registry = new TestManagerRegistry(TestManagerRegistry::connectionParams($this->path), [__DIR__ . '/Entities']);
        // laravel-doctrine binds its registry as ManagerRegistry::class
        $this->app->instance(ManagerRegistry::class, $this->registry);

        $em = $this->em();
        $metadata = array_map(
            static fn(string $class) => $em->getClassMetadata($class),
            [RepoCompany::class, RepoTag::class, RepoMember::class]
        );
        $schema_tool = new SchemaTool($em);
        $schema_tool->dropSchema($metadata);
        $schema_tool->createSchema($metadata);

        $acme = new RepoCompany(1, 'Acme');
        $globex = new RepoCompany(2, 'Globex');
        $red = new RepoTag(1, 'red');
        $blue = new RepoTag(2, 'blue');
        $rows = [
            $acme, $globex, $red, $blue,
            new RepoMember(1, 'ana@acme.com', 'Ana', 'Diaz', $acme, [$red, $blue]),
            new RepoMember(2, 'bob@acme.com', 'Bob', 'Roe', $acme, [$red]),
            new RepoMember(3, 'cid@globex.com', 'Cid', 'Diaz', $globex),
            new RepoMember(4, 'dan@x.org', 'Dan', 'Poe', null, [$blue]),
        ];
        foreach ($rows as $row) {
            $em->persist($row);
        }
        $em->flush();
        $em->clear();
    }

    protected function tearDown(): void
    {
        $this->em()->getConnection()->close();
        @unlink($this->path);
        parent::tearDown();
    }

    private function em(): EntityManager
    {
        return $this->registry->getManager(TestManagerRegistry::Name);
    }

    /**
     * Resolved as the applications resolve their repositories, once, from the entity manager of that time.
     */
    private function repository(): RepoMemberRepository
    {
        return $this->em()->getRepository(RepoMember::class);
    }

    private static function ids(array $members): array
    {
        return array_map(static fn(RepoMember $member) => $member->getId(), $members);
    }

    public function testImplementsIBaseRepository(): void
    {
        $repository = $this->repository();

        $this->assertInstanceOf(DoctrineRepository::class, $repository);
        $this->assertInstanceOf(IBaseRepository::class, $repository);
    }

    /**
     * @return array<string, array{callable(RepoMemberRepository): RepoMember[]}>
     */
    public static function readers(): array
    {
        return [
            'getById' => [fn(RepoMemberRepository $r) => [$r->getById(1)]],
            'getByIdRefreshed' => [fn(RepoMemberRepository $r) => [$r->getByIdRefreshed(1)]],
            'find' => [fn(RepoMemberRepository $r) => [$r->find(1)]],
            'findBy' => [fn(RepoMemberRepository $r) => $r->findBy(['last_name' => 'Diaz'])],
            'findOneBy' => [fn(RepoMemberRepository $r) => [$r->findOneBy(['email' => 'ana@acme.com'])]],
            'findAll' => [fn(RepoMemberRepository $r) => $r->findAll()],
            'getAll' => [fn(RepoMemberRepository $r) => $r->getAll()],
            'magic findByEmail' => [fn(RepoMemberRepository $r) => $r->findByEmail('ana@acme.com')],
            'matching' => [fn(RepoMemberRepository $r) => $r->matching(Criteria::create()->where(Criteria::expr()->eq('last_name', 'Diaz')))->toArray()],
            'createQueryBuilder' => [fn(RepoMemberRepository $r) => $r->createQueryBuilder('m')->getQuery()->getResult()],
            'getAllByPage' => [fn(RepoMemberRepository $r) => $r->getAllByPage(new PagingInfo(1, 10))->getItems()],
        ];
    }

    /**
     * The registry replaces its entity manager when one is closed or broken (a failed flush, a retried
     * transaction). A repository resolved before that is a container singleton in the applications: it must
     * read through the new manager, never the one it was built with.
     */
    #[DataProvider('readers')]
    public function testReadsThroughTheEntityManagerTheRegistryHasNow(callable $read): void
    {
        $repository = $this->repository();
        $old = $this->em();
        $old->close();
        $this->registry->resetManager(TestManagerRegistry::Name);
        $new = $this->em();
        $this->assertNotSame($old, $new);

        $members = $read($repository);

        $this->assertNotEmpty($members);
        foreach ($members as $member) {
            $this->assertTrue($new->contains($member), 'the entity belongs to the entity manager the registry has now');
            $this->assertFalse($old->contains($member));
        }
    }

    public function testCountsThroughTheEntityManagerTheRegistryHasNow(): void
    {
        $repository = $this->repository();
        $this->em()->close();
        $this->registry->resetManager(TestManagerRegistry::Name);
        $new = $this->em();

        // the new entity manager runs on a new connection: a row it has not committed is only seen through it
        $new->getConnection()->beginTransaction();
        try {
            $new->persist(new RepoMember(5, 'eve@acme.com', 'Eve', 'Diaz', null));
            $new->flush();

            $this->assertSame(3, $repository->count(['last_name' => 'Diaz']));
            $this->assertSame(3, $repository->getFastCount(FilterParser::parse(['last_name==Diaz'], ['last_name' => ['==']])));
        } finally {
            $new->getConnection()->rollBack();
        }
    }

    public function testWritesThroughTheEntityManagerTheRegistryHasNow(): void
    {
        $repository = $this->repository();
        $old = $this->em();
        $old->close();
        $this->registry->resetManager(TestManagerRegistry::Name);

        $member = new RepoMember(5, 'eve@acme.com', 'Eve', 'Diaz', null);
        $repository->add($member, true);
        $this->assertTrue($this->em()->contains($member));
        // add() with $sync flushes: the row is in the database before any other flush
        $this->assertSame(1, $repository->count(['email' => 'eve@acme.com']));

        $repository->delete($member);
        $this->em()->flush();
        $this->em()->clear();
        $this->assertNull($repository->getById(5));
    }

    public function testFindersReturnTheMatchingEntities(): void
    {
        $repository = $this->repository();

        $this->assertSame([1, 3], self::ids($repository->findBy(['last_name' => 'Diaz'], ['id' => 'ASC'])));
        $this->assertSame([3], self::ids($repository->findBy(['last_name' => 'Diaz'], ['id' => 'DESC'], 1)));
        $this->assertSame(2, $repository->findOneBy(['email' => 'bob@acme.com'])->getId());
        $this->assertNull($repository->findOneBy(['email' => 'nobody@acme.com']));
        $this->assertSame(2, $repository->count(['last_name' => 'Diaz']));
        $this->assertSame(4, $repository->count());
        $this->assertCount(2, $repository->matching(Criteria::create()->where(Criteria::expr()->eq('last_name', 'Diaz'))));
        $this->assertSame('Bob', $repository->getById(2)->getFirstName());
        $this->assertNull($repository->getById(99));
    }

    public function testGetAllByPageAppliesTheFilterTheOrderAndThePage(): void
    {
        $repository = $this->repository();
        $filter = FilterParser::parse(['company==Acme'], ['company' => ['==']]);
        $order = OrderParser::parse('-id', ['id']);

        $first = $repository->getAllByPage(new PagingInfo(1, 1), $filter, $order);
        $second = $repository->getAllByPage(new PagingInfo(2, 1), $filter, $order);

        $this->assertSame(2, $first->getTotal());
        $this->assertSame(2, $first->getLastPage());
        $this->assertSame([2], self::ids($first->getItems()));
        $this->assertSame([1], self::ids($second->getItems()));
    }

    /**
     * Ana has both tags: the joined rows must not count her twice nor fill the page with her twice.
     */
    public function testPaginatedQueriesCountEachEntityOnceWhenAJoinedCollectionMatchesTwice(): void
    {
        $repository = $this->repository();
        $filter = FilterParser::parse(['tag==red,tag==blue'], ['tag' => ['==']]);

        $page = $repository->getAllByPage(new PagingInfo(1, 10), $filter, OrderParser::parse('+id', ['id']));

        $this->assertSame(3, $page->getTotal());
        $this->assertSame([1, 2, 4], self::ids($page->getItems()));
        // a page of 2: Ana's two joined rows must not fill it
        $first = $repository->getAllByPage(new PagingInfo(1, 2), $filter, OrderParser::parse('+id', ['id']));
        $this->assertSame([1, 2], self::ids($first->getItems()));
        $this->assertSame(3, $repository->getFastCount($filter));
        $this->assertSame([1, 2, 4], $repository->getAllIdsByPage(new PagingInfo(1, 10), $filter));
    }

    public function testGetAllIdsByPageOrdersByIdWhenNoOrderIsGiven(): void
    {
        $repository = $this->repository();
        $filter = FilterParser::parse(['last_name==Diaz'], ['last_name' => ['==']]);
        // an index the database reads the Diaz rows from with the highest id first: without an ORDER BY they come 3, 1
        $this->em()->getConnection()->executeStatement('CREATE INDEX repo_member_diaz ON repo_member (last_name, id DESC)');

        $this->assertSame([1, 3], $repository->getAllIdsByPage(new PagingInfo(1, 10), $filter));
        $this->assertSame([3], $repository->getAllIdsByPage(new PagingInfo(2, 1), $filter));
        $this->assertSame([3, 1], $repository->getAllIdsByPage(new PagingInfo(1, 10), $filter, OrderParser::parse('-id', ['id'])));
    }

    public function testGetByIdRefreshedReloadsAManagedEntity(): void
    {
        $repository = $this->repository();
        $member = $repository->getById(1);
        $this->em()->getConnection()->executeStatement("UPDATE repo_member SET first_name = 'Ann' WHERE id = 1");

        $this->assertSame('Ana', $repository->getById(1)->getFirstName(), 'getById returns the managed entity as it is');
        $this->assertSame($member, $repository->getByIdRefreshed(1));
        $this->assertSame('Ann', $member->getFirstName());
    }

    public function testGetByIdExclusiveLockNeedsATransaction(): void
    {
        $repository = $this->repository();

        $member = $this->em()->wrapInTransaction(fn() => $repository->getByIdExclusiveLock(2));
        $this->assertSame(2, $member->getId());

        $this->expectException(TransactionRequiredException::class);
        $repository->getByIdExclusiveLock(2);
    }

    public function testGetByIdExclusiveLockReloadsAManagedEntityFromTheLockedRow(): void
    {
        $repository = $this->repository();
        $member = $repository->getById(3);
        $this->em()->getConnection()->executeStatement("UPDATE repo_member SET first_name = 'Sid' WHERE id = 3");

        $locked = $this->em()->wrapInTransaction(fn() => $repository->getByIdExclusiveLock(3));

        $this->assertSame($member, $locked);
        $this->assertSame('Sid', $member->getFirstName());
        $this->assertNull($this->em()->wrapInTransaction(fn() => $repository->getByIdExclusiveLock(99)));
    }

    /**
     * doctrine/orm 3 has no clear of a single entity class: the repository clears the whole manager.
     */
    public function testClearDetachesEveryEntityOfTheEntityManager(): void
    {
        $repository = $this->repository();
        $member = $repository->getById(1);
        $company = $member->getCompany();
        $company->getName();

        $repository->clear();

        $this->assertFalse($this->em()->contains($member));
        $this->assertFalse($this->em()->contains($company));
        $this->assertNotSame($member, $repository->getById(1));
    }
}

<?php namespace Libs\Utils\Doctrine;
/**
 * Copyright 2016 OpenStack Foundation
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

use Doctrine\Common\Collections\AbstractLazyCollection;
use Doctrine\Common\Collections\Criteria;
use Doctrine\Common\Collections\Selectable;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\LazyCriteriaCollection;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\ResultSetMappingBuilder;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Doctrine\Persistence\ManagerRegistry;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Log;
use models\utils\IBaseRepository;
use utils\Filter;
use utils\Order;
use utils\PagingInfo;
use utils\PagingResponse;

/**
 * Base class of the Doctrine repositories of the application.
 *
 * Every method reads the entity manager from the Doctrine registry of the application when it is called
 * (getEntityManager()), never the one the repository was built with. The repositories are container
 * singletons, and the registry replaces its entity manager when one is closed or broken (a failed
 * flush, a transaction retried by services\utils\DoctrineTransactionService, a queue worker reopening a
 * closed manager): a repository built before that keeps working on the new manager.
 * Doctrine\ORM\EntityRepository keeps the manager it was built with in a private property, so this class
 * overrides each of its methods that reads it.
 *
 * A concrete repository sets $manager_name to the name of its entity manager.
 */
abstract class DoctrineRepository extends EntityRepository implements IBaseRepository
{
    /**
     * passed to the Paginator of the paginated queries: true counts and pages the root entities when
     * the query fetch-joins a collection
     * @var bool
     */
    protected $fetchJoinCollection = true;

    /**
     * name of the entity manager in the Doctrine registry, null for the default one
     * @var string|null
     */
    protected $manager_name;

    public function __construct(EntityManagerInterface $em, ClassMetadata $class)
    {
        parent::__construct($em, $class);
    }

    /**
     * The current entity manager of the registry (laravel-doctrine binds the registry as
     * ManagerRegistry::class, as its Registry facade resolves it).
     */
    protected function getEntityManager(): EntityManagerInterface
    {
        return Container::getInstance()->make(ManagerRegistry::class)->getManager($this->manager_name);
    }

    public function getById($id)
    {
        return $this->find($id);
    }

    /**
     * @param int $id
     * @return object|null the entity, reloaded from the database when it was already managed
     */
    public function getByIdRefreshed($id)
    {
        return $this->find($id, null, null, true);
    }

    /**
     * Reads the entity with SELECT ... FOR UPDATE: call it inside a transaction. An entity that was already
     * managed is reloaded from the locked row.
     *
     * Two things a caller must know. The SELECT also locks the rows Doctrine joins to load the entity (an eager
     * association, the inverse side of a one-to-one). And an entity that was already managed is returned even
     * when its row is gone. A repository that needs only its own row locked, or null for a missing row,
     * overrides this method with a query.
     * @param int $id
     * @return object|null
     */
    public function getByIdExclusiveLock($id)
    {
        return $this->find($id, LockMode::PESSIMISTIC_WRITE);
    }

    /**
     * @param object $entity
     * @param bool $sync flush the entity at once
     * @return void
     */
    public function add($entity, $sync = false)
    {
        $this->getEntityManager()->persist($entity);
        if ($sync)
            $this->getEntityManager()->flush($entity);
    }

    /**
     * @param object $entity
     * @return void
     */
    public function delete($entity)
    {
        $this->getEntityManager()->remove($entity);
    }

    /**
     * @return object[]
     */
    public function getAll()
    {
        return $this->findAll();
    }

    /**
     * @return string the entity class the paginated queries select from, with the alias e
     */
    protected abstract function getBaseEntity();

    /**
     * @return array the filter mappings of getAllByPage, receives the Filter as first argument
     */
    protected abstract function getFilterMappings();

    /**
     * @return array the order mappings of getAllByPage, receives the Filter as first argument
     */
    protected abstract function getOrderMappings();

    /**
     * @param QueryBuilder $query
     * @return QueryBuilder
     */
    protected abstract function applyExtraFilters(QueryBuilder $query);

    /**
     * @param QueryBuilder $query
     * @param Filter|null $filter
     * @param Order|null $order
     * @return QueryBuilder
     */
    protected abstract function applyExtraJoins(QueryBuilder $query, ?Filter $filter = null, ?Order $order = null);

    /**
     * @param QueryBuilder $query
     * @param Filter|null $filter
     * @param Order|null $order
     * @return QueryBuilder
     */
    protected function applyExtraSelects(QueryBuilder $query, ?Filter $filter = null, ?Order $order = null): QueryBuilder
    {
        return $query;
    }

    /**
     * A page of the query $fnQuery builds, with the joins, selects, filters and order of the repository.
     * With no $order, $fnDefaultFilter receives the query to give it a default order.
     *
     * @param callable $fnQuery
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @param callable|null $fnDefaultFilter
     * @return PagingResponse
     */
    protected function getParametrizedAllByPage
    (
        callable $fnQuery,
        PagingInfo $paging_info,
        ?Filter $filter = null,
        ?Order $order = null,
        ?callable $fnDefaultFilter = null
    )
    {
        $query = $this->buildPageQuery(call_user_func($fnQuery), $paging_info, $filter, $order, $fnDefaultFilter);

        Log::debug(sprintf("DoctrineRepository::getParametrizedAllByPage DQL %s", $query->getDQL()));
        $start = time();

        $paginator = new Paginator($query, $this->fetchJoinCollection);
        $total = $paginator->count();

        Log::debug(sprintf("DoctrineRepository::getParametrizedAllByPage count %s time %s", $total, time() - $start));
        $start = time();

        $data = [];
        foreach ($paginator as $entity)
            $data[] = $entity;

        Log::debug(sprintf("DoctrineRepository::getParametrizedAllByPage entities hydratation time %s", time() - $start));

        return $this->toPagingResponse($paging_info, $total, $data);
    }

    /**
     * The ids (column id) of a page of the query $fnQuery builds, which selects e.id.
     *
     * @param callable $fnQuery
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @param callable|null $fnDefaultFilter
     * @return array
     */
    public function getParametrizedAllIdsByPage
    (
        callable $fnQuery,
        PagingInfo $paging_info,
        ?Filter $filter = null,
        ?Order $order = null,
        ?callable $fnDefaultFilter = null
    ): array
    {
        $query = $this->buildPageQuery(call_user_func($fnQuery), $paging_info, $filter, $order, $fnDefaultFilter);
        $res = $query->getQuery()->getArrayResult();
        return array_column($res, 'id');
    }

    /**
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @return PagingResponse
     */
    public function getAllByPage(PagingInfo $paging_info, ?Filter $filter = null, ?Order $order = null)
    {
        $query = $this->buildPageQuery
        (
            $this->getEntityManager()
                ->createQueryBuilder()
                ->select("e")
                ->from($this->getBaseEntity(), "e"),
            $paging_info,
            $filter,
            $order
        );

        $paginator = new Paginator($query, $this->fetchJoinCollection);
        $total = $paginator->count();

        $data = [];
        foreach ($paginator as $entity)
            $data[] = $entity;

        return $this->toPagingResponse($paging_info, $total, $data);
    }

    /**
     * COUNT(DISTINCT e.id) of the entities that match the filter, without loading them.
     *
     * @param Filter|null $filter
     * @param Order|null $order
     * @return int
     */
    public function getFastCount(?Filter $filter = null, ?Order $order = null)
    {
        $query = $this->getEntityManager()
            ->createQueryBuilder()
            ->select('COUNT(DISTINCT e.id)')
            ->from($this->getBaseEntity(), "e")
            ->distinct(false);

        $query = $this->applyRepositoryCriteria($query, $filter, $order);

        return (int)$query->getQuery()->getSingleScalarResult();
    }

    /**
     * With no explicit $order, the ids are ordered by e.id ASC, so paging through a filtered result is
     * deterministic: LIMIT/OFFSET with no ORDER BY lets MySQL return a different row order per page,
     * skipping or repeating rows across pages.
     *
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @return array
     */
    public function getAllIdsByPage(PagingInfo $paging_info, ?Filter $filter = null, ?Order $order = null): array
    {
        return $this->getParametrizedAllIdsByPage
        (
            function () {
                return $this->getEntityManager()
                    ->createQueryBuilder()
                    ->distinct(true)
                    ->select("e.id")
                    ->from($this->getBaseEntity(), "e");
            },
            $paging_info,
            $filter,
            $order,
            function ($query) {
                return $query->addOrderBy("e.id", 'ASC');
            }
        );
    }

    /**
     * A page of $query with the given filter and order mappings, without the joins, selects and extra
     * filters of the repository.
     *
     * @param QueryBuilder $query
     * @param PagingInfo $paging_info
     * @param Filter|null $filter
     * @param Order|null $order
     * @param array $filterMappings
     * @param array $orderMappings
     * @return PagingResponse
     */
    protected function getAllAbstractByPage
    (
        QueryBuilder $query,
        PagingInfo $paging_info,
        ?Filter $filter = null,
        ?Order $order = null,
        array $filterMappings = [],
        array $orderMappings = []
    ): PagingResponse
    {
        if (!is_null($filter) && count($filterMappings) > 0) {
            $filter->apply2Query($query, $filterMappings);
        }

        if (!is_null($order) && count($orderMappings) > 0) {
            $order->apply2Query($query, $orderMappings);
        }

        $query = $query
            ->setFirstResult($paging_info->getOffset())
            ->setMaxResults($paging_info->getPerPage());

        $paginator = new Paginator($query, $this->fetchJoinCollection);
        $total = $paginator->count();

        $data = [];
        foreach ($paginator as $entity)
            $data[] = $entity;

        return $this->toPagingResponse($paging_info, $total, $data);
    }

    /**
     * Applies, in this order, the extra joins, the extra selects, the filter, the extra filters and the
     * order of the repository.
     */
    private function applyRepositoryCriteria
    (
        QueryBuilder $query,
        ?Filter $filter,
        ?Order $order,
        ?callable $fnDefaultFilter = null
    ): QueryBuilder
    {
        $query = $this->applyExtraJoins($query, $filter, $order);

        $query = $this->applyExtraSelects($query, $filter, $order);

        if (!is_null($filter)) {
            $filter->apply2Query($query, $this->getFilterMappings($filter));
        }

        $query = $this->applyExtraFilters($query);

        if (!is_null($order)) {
            $order->apply2Query($query, $this->getOrderMappings($filter));
        } else if (!is_null($fnDefaultFilter)) {
            $query = call_user_func($fnDefaultFilter, $query);
        }

        return $query;
    }

    private function buildPageQuery
    (
        QueryBuilder $query,
        PagingInfo $paging_info,
        ?Filter $filter,
        ?Order $order,
        ?callable $fnDefaultFilter = null
    ): QueryBuilder
    {
        return $this->applyRepositoryCriteria($query, $filter, $order, $fnDefaultFilter)
            ->setFirstResult($paging_info->getOffset())
            ->setMaxResults($paging_info->getPerPage());
    }

    private function toPagingResponse(PagingInfo $paging_info, int $total, array $data): PagingResponse
    {
        return new PagingResponse
        (
            $total,
            $paging_info->getPerPage(),
            $paging_info->getCurrentPage(),
            $paging_info->getLastPage($total),
            $data
        );
    }

    /**
     * Creates a new QueryBuilder instance that is prepopulated for this entity name.
     *
     * @param string $alias
     * @param string|null $indexBy The index for the from.
     *
     * @return QueryBuilder
     */
    public function createQueryBuilder($alias, $indexBy = null): QueryBuilder
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select($alias)
            ->from($this->getEntityName(), $alias, $indexBy);
    }

    /**
     * Creates a new result set mapping builder for this entity.
     *
     * The column naming strategy is "INCREMENT".
     *
     * @param string $alias
     *
     * @return ResultSetMappingBuilder
     */
    public function createResultSetMappingBuilder($alias): ResultSetMappingBuilder
    {
        $rsm = new ResultSetMappingBuilder($this->getEntityManager(), ResultSetMappingBuilder::COLUMN_RENAMING_INCREMENT);
        $rsm->addRootEntityFromClassMetadata($this->getEntityName(), $alias);

        return $rsm;
    }

    /**
     * Detaches every entity of the entity manager, not only those of this repository: doctrine/orm 3
     * removed the clear of a single entity class.
     *
     * @return void
     */
    public function clear(): void
    {
        $this->getEntityManager()->clear();
    }

    /**
     * Finds an entity by its primary key / identifier.
     *
     * @param mixed $id The identifier.
     * @param int|null $lockMode One of the \Doctrine\DBAL\LockMode::* constants
     *                              or NULL if no specific lock mode should be used
     *                              during the search.
     * @param int|null $lockVersion The lock version.
     * @param bool $refresh reload the entity from the database when it was already managed
     *
     * @return object|null The entity instance or NULL if the entity can not be found.
     */
    public function find($id, $lockMode = null, $lockVersion = null, $refresh = false): ?object
    {
        $em = $this->getEntityManager();
        $res = $em->find($this->getEntityName(), $id, $lockMode, $lockVersion);
        if ($refresh && !is_null($res))
            $em->refresh($res);
        return $res;
    }

    /**
     * Finds entities by a set of criteria.
     *
     * @param array $criteria
     * @param array|null $orderBy
     * @param int|null $limit
     * @param int|null $offset
     *
     * @return array The objects.
     */
    public function findBy(array $criteria, ?array $orderBy = null, $limit = null, $offset = null): array
    {
        $persister = $this->getEntityManager()->getUnitOfWork()->getEntityPersister($this->getEntityName());

        return $persister->loadAll($criteria, $orderBy, $limit, $offset);
    }

    /**
     * Finds a single entity by a set of criteria.
     *
     * @param array $criteria
     * @param array|null $orderBy
     *
     * @return object|null The entity instance or NULL if the entity can not be found.
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object
    {
        $persister = $this->getEntityManager()->getUnitOfWork()->getEntityPersister($this->getEntityName());

        return $persister->load($criteria, null, null, [], null, 1, $orderBy);
    }

    /**
     * Counts entities by a set of criteria.
     *
     * @param array $criteria
     *
     * @return int The cardinality of the objects that match the given criteria.
     */
    public function count(array $criteria = []): int
    {
        return $this->getEntityManager()->getUnitOfWork()->getEntityPersister($this->getEntityName())->count($criteria);
    }

    /**
     * Select all elements from a selectable that match the expression and
     * return a new collection containing these elements.
     *
     * @param Criteria $criteria
     *
     * @return AbstractLazyCollection&Selectable
     */
    public function matching(Criteria $criteria): AbstractLazyCollection&Selectable
    {
        $persister = $this->getEntityManager()->getUnitOfWork()->getEntityPersister($this->getEntityName());

        return new LazyCriteriaCollection($persister, $criteria);
    }
}

<?php namespace Tests\Repositories;

use Doctrine\ORM\QueryBuilder;
use Libs\Utils\Doctrine\DoctrineRepository;
use Tests\Repositories\Entities\RepoMember;
use Tests\Transactions\TestManagerRegistry;
use utils\Filter;
use utils\Order;

/**
 * A repository as the applications write them: the joins the filters and the order need, and the mappings.
 */
class RepoMemberRepository extends DoctrineRepository
{
    protected $manager_name = TestManagerRegistry::Name;

    protected function getBaseEntity()
    {
        return RepoMember::class;
    }

    protected function getFilterMappings()
    {
        return [
            'email' => 'e.email',
            'last_name' => 'e.last_name',
            'company' => 'c.name',
            'tag' => 't.name',
        ];
    }

    protected function getOrderMappings()
    {
        return [
            'id' => 'e.id',
            'last_name' => 'e.last_name',
        ];
    }

    protected function applyExtraFilters(QueryBuilder $query)
    {
        return $query;
    }

    protected function applyExtraJoins(QueryBuilder $query, ?Filter $filter = null, ?Order $order = null)
    {
        // the tags join gives one row per tag: the paginated queries must still count and page members
        return $query->leftJoin('e.company', 'c')->leftJoin('e.tags', 't');
    }
}

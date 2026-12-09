<?php namespace Tests\Filters;

use Tests\DoctrineTestCase;
use utils\DoctrineCaseFilterMapping;
use utils\DoctrineFilterMapping;
use utils\DoctrineInFilterMapping;
use utils\DoctrineJoinFilterMapping;
use utils\DoctrineLeftJoinFilterMapping;
use utils\DoctrineNotInFilterMapping;
use utils\DoctrineSwitchFilterMapping;
use utils\Filter;
use utils\FilterElement;
use utils\FilterParser;
use utils\SQLInFilterMapping;
use utils\SQLInstanceOfFilterMapping;
use utils\SQLNotInFilterMapping;

/**
 * Filter mapping classes: the Doctrine ones are applied to a QueryBuilder and
 * checked by the rows returned (see DoctrineTestCase for the seeded data), the
 * SQL ones by the raw SQL they produce.
 */
final class FilterMappingsTest extends DoctrineTestCase
{
    private function matching(array $expressions, array $allowed, array $mappings): array
    {
        $query = $this->invitations();
        FilterParser::parse($expressions, $allowed)->apply2Query($query, $mappings);
        $ids = $this->ids($query);
        sort($ids);
        return $ids;
    }

    public function testDoctrineFilterMapping(): void
    {
        $ids = $this->matching(
            ['first_name==John||Jane'],
            ['first_name' => ['==']],
            ['first_name' => new DoctrineFilterMapping('e.first_name :operator :value')]
        );

        $this->assertSame([1, 2], $ids);
    }

    public function testJoinMappingAddsAnInnerJoin(): void
    {
        $query = $this->invitations();
        FilterParser::parse(['summit_id==1'], ['summit_id' => ['==']])->apply2Query($query, [
            'summit_id' => new DoctrineJoinFilterMapping('e.summit', 's', 's.id :operator :value'),
        ]);

        $this->assertStringContainsString('INNER JOIN e.summit s', $query->getDQL());
        $ids = $this->ids($query);
        sort($ids);
        $this->assertSame([1, 3], $ids);
    }

    public function testLeftJoinMappingOnACollection(): void
    {
        $query = $this->invitations();
        FilterParser::parse(['tag==staff'], ['tag' => ['==']])->apply2Query($query, [
            'tag' => new DoctrineLeftJoinFilterMapping('e.tags', 't', 't.tag :operator :value'),
        ]);

        $this->assertStringContainsString('LEFT JOIN e.tags t', $query->getDQL());
        $ids = $this->ids($query);
        sort($ids);
        $this->assertSame([2, 3], $ids);
    }

    public function testSwitchMappingPicksTheCaseForTheValue(): void
    {
        $mappings = [
            'is_sent' => new DoctrineSwitchFilterMapping([
                'true' => new DoctrineCaseFilterMapping('true', 'e.hash is not null'),
                'false' => new DoctrineCaseFilterMapping('false', 'e.hash is null'),
            ]),
        ];

        $this->assertSame([1, 3], $this->matching(['is_sent==true'], ['is_sent' => ['==']], $mappings));
        $this->assertSame([2], $this->matching(['is_sent==false'], ['is_sent' => ['==']], $mappings));
    }

    public function testInAndNotInMappings(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeEqual('id', [1, 2]));
        $filter->addFilterCondition(FilterElement::makeEqual('not_id', [1]));

        $query = $this->invitations();
        $filter->apply2Query($query, [
            'id' => new DoctrineInFilterMapping('e.id'),
            'not_id' => new DoctrineNotInFilterMapping('e.id'),
        ]);

        $this->assertSame([2], $this->ids($query));
    }

    public function testSqlInAndNotInMappings(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeEqual('id', ['10', '20']));
        $filter->addFilterCondition(FilterElement::makeEqual('not_id', ['30']));

        $sql = $filter->toRawSQL([
            'id' => new SQLInFilterMapping('t.ID'),
            'not_id' => new SQLNotInFilterMapping('t.ID'),
        ]);

        $this->assertSame('(t.ID IN (:param_1,:param_2)) AND (t.ID NOT IN (:param_3))', self::normalize($sql));
        $this->assertSame(['param_1' => '10', 'param_2' => '20', 'param_3' => '30'], $filter->getSQLBindings());
    }

    public function testSqlInstanceOfMappingTranslatesTheClassName(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeEqual('class_name', 'presentation'));

        $sql = $filter->toRawSQL([
            'class_name' => new SQLInstanceOfFilterMapping('e', ['presentation' => 'models\summit\Presentation']),
        ]);

        $this->assertSame("(e.ClassName = 'Presentation')", $sql);
    }
}

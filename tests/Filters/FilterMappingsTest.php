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
use utils\SQLRawFilterMapping;
use utils\SQLSwitchFilterMapping;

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

    public function testSqlInMappingResetsItsBindingsBetweenUses(): void
    {
        $mapping = new SQLInFilterMapping('t.ID');

        $mapping->toRawSQL(FilterElement::makeEqual('id', ['10', '20']));
        $sql = $mapping->toRawSQL(FilterElement::makeEqual('id', ['30']), [], 5);

        $this->assertSame('t.ID IN (:param_5)', $sql);
        $this->assertSame(['param_5' => '30'], $mapping->getBindings());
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

    public function testSqlRawMappingBindsTheValueAndRendersTheOperator(): void
    {
        $mapping = new SQLRawFilterMapping('E.CategoryID :operator :value');

        $sql = $mapping->toRawSQL(FilterElement::makeEqual('track_id', '5'));

        $this->assertSame('E.CategoryID = :param_1', $sql);
        $this->assertSame(['param_1' => '5'], $mapping->getBindings());
    }

    public function testSqlRawMappingContinuesTheCallersParameterNumbering(): void
    {
        $mapping = new SQLRawFilterMapping('E.TypeID :operator :value');

        $sql = $mapping->toRawSQL(FilterElement::makeEqual('type_id', '7'), ['param_1' => 'a', 'param_2' => 'b']);

        $this->assertSame('E.TypeID = :param_3', $sql);
        $this->assertSame(['param_3' => '7'], $mapping->getBindings());
    }

    public function testSqlRawMappingRendersEachValueWithTheSameFieldOperator(): void
    {
        $mapping = new SQLRawFilterMapping('E.CategoryID :operator :value');

        $or = $mapping->toRawSQL(FilterElement::makeEqual('track_id', ['5', '6'], 'OR'));
        $this->assertSame('( (E.CategoryID = :param_1) OR (E.CategoryID = :param_2) )', $or);
        $this->assertSame(['param_1' => '5', 'param_2' => '6'], $mapping->getBindings());

        $and = $mapping->toRawSQL(FilterElement::makeEqual('track_id', ['5', '6'], 'AND'));
        $this->assertSame('( (E.CategoryID = :param_1) AND (E.CategoryID = :param_2) )', $and);
    }

    public function testSqlRawMappingKeepsAConditionWithItsOwnOrTogetherWhenAndingValues(): void
    {
        $mapping = new SQLRawFilterMapping('E.A :operator :value OR E.Active = 1');

        $sql = $mapping->toRawSQL(FilterElement::makeEqual('a', ['1', '2'], 'AND'));

        $this->assertSame('( (E.A = :param_1 OR E.Active = 1) AND (E.A = :param_2 OR E.Active = 1) )', $sql);
    }

    public function testSqlRawMappingRejectsAConditionWithoutTheValuePlaceholder(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new SQLRawFilterMapping('E.Published = 1');
    }

    /**
     * :values and :value_x are other placeholders: rendering would turn them into
     * :param_1s / :param_1_x, which no binding matches, also next to a valid :value.
     */
    public function testSqlRawMappingRejectsAPlaceholderThatStartsWithValue(): void
    {
        $conditions = [
            'E.A = :values',
            'E.A = :value_x',
            'E.A = :value OR E.B = :values',
            'E.A = :value OR E.B = :value_x',
        ];
        foreach ($conditions as $condition) {
            try {
                new SQLRawFilterMapping($condition);
                $this->fail(sprintf('%s was accepted', $condition));
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString($condition, $e->getMessage());
            }
        }
    }

    public function testSqlRawMappingYieldsNothingForAnEmptyListOfValues(): void
    {
        $mapping = new SQLRawFilterMapping('t.A :operator :value');

        $this->assertSame('', $mapping->toRawSQL(FilterElement::makeEqual('a', [])));
        $this->assertSame([], $mapping->getBindings());

        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeEqual('a', []));
        $filter->addFilterCondition(FilterElement::makeEqual('b', 'B'));

        $this->assertSame(
            '(t.B = :param_1)',
            $filter->toRawSQL(['a' => $mapping, 'b' => new SQLRawFilterMapping('t.B :operator :value')])
        );
        $this->assertSame(['param_1' => 'B'], $filter->getSQLBindings());
    }

    public function testSqlRawMappingAndsTheBoundsOfABetween(): void
    {
        $mapping = new SQLRawFilterMapping('E.Duration :operator :value');

        $sql = $mapping->toRawSQL(FilterElement::makeBetween('duration', ['5', '10']));

        $this->assertSame('( (E.Duration >= :param_1) AND (E.Duration <= :param_2) )', $sql);
    }

    public function testSqlRawMappingStartsAtTheGivenParameterNumber(): void
    {
        $mapping = new SQLRawFilterMapping('E.TypeID :operator :value');

        $sql = $mapping->toRawSQL(FilterElement::makeEqual('type_id', '7'), [], 4);

        $this->assertSame('E.TypeID = :param_4', $sql);
        $this->assertSame(['param_4' => '7'], $mapping->getBindings());
    }

    /**
     * A caller may start toRawSQL above param_1 (a second call over the same filter
     * continues the numbering of the first): mappings that bind values must continue
     * from that number, not from the count of bindings, or two conditions share a name
     * and one compares against the other's value.
     */
    public function testRawSQLNumbersEveryMappingFromTheGivenStart(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeEqual('a', 'A'));
        $filter->addFilterCondition(FilterElement::makeEqual('b', 'B'));
        $filter->addFilterCondition(FilterElement::makeEqual('c', ['C1', 'C2']));

        $sql = $filter->toRawSQL([
            'a' => 't.A',
            'b' => new SQLRawFilterMapping('t.B :operator :value'),
            'c' => new SQLInFilterMapping('t.C'),
        ], 2);

        $this->assertSame('(t.A = :param_2) AND (t.B = :param_3) AND (t.C IN (:param_4,:param_5))', self::normalize(str_replace(' )', ')', $sql)));
        $this->assertSame(
            ['param_2' => 'A', 'param_3' => 'B', 'param_4' => 'C1', 'param_5' => 'C2'],
            $filter->getSQLBindings()
        );
    }

    public function testRawSQLNumbersAMappingThatComesFirstFromTheGivenStart(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeEqual('b', 'B'));
        $filter->addFilterCondition(FilterElement::makeEqual('a', 'A'));

        $sql = $filter->toRawSQL([
            'a' => 't.A',
            'b' => new SQLRawFilterMapping('t.B :operator :value'),
        ], 3);

        $this->assertSame('(t.B = :param_3) AND (t.A = :param_4)', self::normalize(str_replace(' )', ')', $sql)));
        $this->assertSame(['param_3' => 'B', 'param_4' => 'A'], $filter->getSQLBindings());
    }

    public function testSqlRawMappingResetsItsBindingsBetweenUses(): void
    {
        $mapping = new SQLRawFilterMapping('E.CategoryID :operator :value');

        $mapping->toRawSQL(FilterElement::makeEqual('track_id', '5'));
        $mapping->toRawSQL(FilterElement::makeEqual('track_id', '9'), ['param_1' => '5']);

        $this->assertSame(['param_2' => '9'], $mapping->getBindings());
    }

    public function testSqlRawMappingBindsALikeValueWithItsWildcards(): void
    {
        $mapping = new SQLRawFilterMapping('LOWER(E.Title) :operator LOWER(:value)');

        $sql = $mapping->toRawSQL(FilterElement::makeLike('title', 'keynote'));

        $this->assertSame('LOWER(E.Title) like LOWER(:param_1)', $sql);
        $this->assertSame(['param_1' => '%keynote%'], $mapping->getBindings());
    }

    public function testSqlSwitchMappingPicksTheConditionOfEachValue(): void
    {
        $mapping = new SQLSwitchFilterMapping([
            'true' => 'E.Published = 1',
            'false' => SQLSwitchFilterMapping::NoRestriction,
        ]);

        $this->assertSame('( E.Published = 1 )', $mapping->toRawSQL(FilterElement::makeEqual('published', 'true')));
        $this->assertSame('( 1 = 1 )', $mapping->toRawSQL(FilterElement::makeEqual('published', 'false')));
        $this->assertSame(
            '( E.Published = 1 ) OR ( 1 = 1 )',
            $mapping->toRawSQL(FilterElement::makeEqual('published', ['true', 'false'], 'OR'))
        );
        $this->assertSame([], $mapping->getBindings());
    }

    public function testSqlSwitchMappingYieldsNothingForAnUnknownValue(): void
    {
        $mapping = new SQLSwitchFilterMapping(['true' => 'E.Published = 1']);

        $this->assertSame('', $mapping->toRawSQL(FilterElement::makeEqual('published', 'maybe')));
    }
}

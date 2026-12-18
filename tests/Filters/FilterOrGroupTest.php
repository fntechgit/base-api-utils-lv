<?php namespace Tests\Filters;

use Tests\DoctrineTestCase;
use utils\DoctrineCaseFilterMapping;
use utils\DoctrineLeftJoinFilterMapping;
use utils\DoctrineSwitchFilterMapping;
use utils\Filter;
use utils\FilterParser;
use utils\SQLRawFilterMapping;
use utils\SQLSwitchFilterMapping;

/**
 * OR groups (comma-separated conditions in one filter expression), applied with
 * apply2Query (checked by the rows returned, see DoctrineTestCase for the seeded data)
 * and rendered with toRawSQL (checked by the SQL and its bindings).
 *
 * A field without a mapping does not restrict the result, so an OR group holding one
 * must not restrict it either.
 */
final class FilterOrGroupTest extends DoctrineTestCase
{
    private const Allowed = [
        'first_name' => ['=='],
        'last_name' => ['=='],
        'tag' => ['=='],
        'unmapped' => ['=='],
        'other_unmapped' => ['=='],
        'has_notes' => ['=='],
        'has_hash' => ['=='],
        'published' => ['=='],
    ];

    private function matching(array $expressions, array $mappings): array
    {
        $query = $this->invitations();
        FilterParser::parse($expressions, self::Allowed)->apply2Query($query, $mappings);
        $ids = $this->ids($query);
        sort($ids);
        return $ids;
    }

    private static function nameMappings(): array
    {
        return [
            'first_name' => Filter::buildStringField('e.first_name'),
            'last_name' => Filter::buildStringField('e.last_name'),
        ];
    }

    /**
     * A switch renders nothing for a value it has no case for (here anything but
     * true / false), so its branch drops out of the group.
     */
    private static function switchMapping(): DoctrineSwitchFilterMapping
    {
        return new DoctrineSwitchFilterMapping([
            'true' => new DoctrineCaseFilterMapping('true', 'e.hash IS NOT NULL'),
            'false' => new DoctrineCaseFilterMapping('false', 'e.hash IS NULL'),
        ]);
    }

    private static function rawSQLMappings(): array
    {
        return [
            'first_name' => new SQLRawFilterMapping('t.FirstName :operator :value'),
            'last_name' => new SQLRawFilterMapping('t.LastName :operator :value'),
        ];
    }

    // -----------------------------------------------------------------
    // apply2Query
    // -----------------------------------------------------------------

    public function testAFullyMappedOrGroupRestricts(): void
    {
        $this->assertSame([1, 2], $this->matching(['first_name==John,last_name==Roe'], self::nameMappings()));
    }

    public function testAnOrGroupWithAnUnmappedFieldDoesNotRestrict(): void
    {
        $this->assertSame([1, 2, 3], $this->matching(['first_name==John,unmapped==1'], self::nameMappings()));
    }

    public function testAnOrGroupWithOnlyUnmappedFieldsDoesNotRestrict(): void
    {
        $this->assertSame([1, 2, 3], $this->matching(['unmapped==1,other_unmapped==2'], self::nameMappings()));
    }

    public function testTheOtherFiltersStillApplyWhenAnOrGroupIsSkipped(): void
    {
        $this->assertSame(
            [1, 3],
            $this->matching(['first_name==Jane,unmapped==1', 'last_name==Doe'], self::nameMappings())
        );
    }

    public function testASkippedOrGroupAddsNoJoin(): void
    {
        $query = $this->invitations();
        FilterParser::parse(['tag==staff,unmapped==1'], self::Allowed)->apply2Query($query, [
            'tag' => new DoctrineLeftJoinFilterMapping('e.tags', 't', 't.tag :operator :value'),
        ]);

        $this->assertStringNotContainsString('JOIN', $query->getDQL());
        $ids = $this->ids($query);
        sort($ids);
        $this->assertSame([1, 2, 3], $ids);
    }

    public function testABranchThatRendersNothingIsLeftOutOfTheGroup(): void
    {
        $mappings = self::nameMappings() + ['has_notes' => self::switchMapping()];

        $this->assertSame([1], $this->matching(['first_name==John,has_notes==1'], $mappings));
        $this->assertSame([1], $this->matching(['has_notes==1,first_name==John'], $mappings));
    }

    public function testAnOrGroupWhoseBranchesAllRenderNothingDoesNotRestrict(): void
    {
        $mappings = ['has_notes' => self::switchMapping(), 'has_hash' => self::switchMapping()];

        $this->assertSame([1, 2, 3], $this->matching(['has_notes==1,has_hash==1'], $mappings));
    }

    // -----------------------------------------------------------------
    // toRawSQL
    // -----------------------------------------------------------------

    public function testRawSQLOrsEveryFilterMappingBranchOfAGroup(): void
    {
        $filter = FilterParser::parse(['first_name==John,last_name==Roe'], self::Allowed);

        $sql = $filter->toRawSQL(self::rawSQLMappings());

        $this->assertSame('(t.FirstName = :param_1 OR t.LastName = :param_2)', $sql);
        $this->assertSame(['param_1' => 'John', 'param_2' => 'Roe'], $filter->getSQLBindings());
    }

    public function testRawSQLNumbersTheBranchesOfAGroupFromTheGivenStart(): void
    {
        $filter = FilterParser::parse(['first_name==John,last_name==Roe'], self::Allowed);

        $sql = $filter->toRawSQL(self::rawSQLMappings(), 2);

        $this->assertSame('(t.FirstName = :param_2 OR t.LastName = :param_3)', $sql);
        $this->assertSame(['param_2' => 'John', 'param_3' => 'Roe'], $filter->getSQLBindings());
    }

    public function testRawSQLLeavesABranchThatRendersNothingOutOfTheGroup(): void
    {
        $mappings = self::rawSQLMappings() + ['published' => new SQLSwitchFilterMapping(['true' => 'E.Published = 1'])];

        foreach (['first_name==John,published==maybe', 'published==maybe,first_name==John'] as $expression) {
            $filter = FilterParser::parse([$expression], self::Allowed);

            $this->assertSame('(t.FirstName = :param_1)', $filter->toRawSQL($mappings), $expression);
            $this->assertSame(['param_1' => 'John'], $filter->getSQLBindings(), $expression);
        }
    }

    public function testRawSQLSkipsAnOrGroupWithAnUnmappedField(): void
    {
        $filter = FilterParser::parse(['first_name==John,unmapped==1', 'last_name==Doe'], self::Allowed);

        $sql = $filter->toRawSQL(self::rawSQLMappings());

        $this->assertSame('(t.LastName = :param_1)', $sql);
        $this->assertSame(['param_1' => 'Doe'], $filter->getSQLBindings());
    }

    public function testRawSQLOfAnOrGroupWithOnlyUnmappedFieldsIsEmpty(): void
    {
        $filter = FilterParser::parse(['unmapped==1,other_unmapped==2'], self::Allowed);

        $this->assertSame('', $filter->toRawSQL(self::rawSQLMappings()));
        $this->assertSame([], $filter->getSQLBindings());
    }
}

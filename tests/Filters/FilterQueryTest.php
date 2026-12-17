<?php namespace Tests\Filters;

use Tests\DoctrineTestCase;
use utils\Filter;
use utils\FilterElement;
use utils\FilterParser;

/**
 * Applies filters with plain field mappings to a Doctrine QueryBuilder and
 * checks the rows returned. See DoctrineTestCase for the seeded data.
 */
final class FilterQueryTest extends DoctrineTestCase
{
    private function matching(array $expressions, array $allowed, array $mappings): array
    {
        $query = $this->invitations();
        FilterParser::parse($expressions, $allowed)->apply2Query($query, $mappings);
        $ids = $this->ids($query);
        sort($ids);
        return $ids;
    }

    public function testLikeOnAStringField(): void
    {
        $ids = $this->matching(
            ['last_name=@do'],
            ['last_name' => ['=@']],
            ['last_name' => Filter::buildStringField('e.last_name')]
        );

        $this->assertSame([1, 3], $ids);
    }

    public function testEmailWithALiteralPlusSign(): void
    {
        $ids = $this->matching(
            ['email==john+doe@x.com'],
            ['email' => ['==']],
            ['email' => Filter::buildEmailField('e.email')]
        );

        $this->assertSame([1], $ids);
    }

    public function testCommaSeparatedConditionsAreOred(): void
    {
        $ids = $this->matching(
            ['first_name==John,first_name==Jane'],
            ['first_name' => ['==']],
            ['first_name' => Filter::buildStringField('e.first_name')]
        );

        $this->assertSame([1, 2], $ids);
    }

    public function testOrMainOperatorAcrossExpressions(): void
    {
        $ids = $this->matching(
            ['or(first_name==John)', 'or(last_name==Roe)'],
            ['first_name' => ['=='], 'last_name' => ['==']],
            [
                'first_name' => Filter::buildStringField('e.first_name'),
                'last_name' => Filter::buildStringField('e.last_name'),
            ]
        );

        $this->assertSame([1, 2], $ids);
    }

    public function testAndMainOperatorAcrossExpressions(): void
    {
        $ids = $this->matching(
            ['last_name==Doe', 'first_name==Bob'],
            ['first_name' => ['=='], 'last_name' => ['==']],
            [
                'first_name' => Filter::buildStringField('e.first_name'),
                'last_name' => Filter::buildStringField('e.last_name'),
            ]
        );

        $this->assertSame([3], $ids);
    }

    public function testSameFieldOrValues(): void
    {
        $ids = $this->matching(
            ['id==1||3'],
            ['id' => ['==']],
            ['id' => Filter::buildIntField('e.id')]
        );

        $this->assertSame([1, 3], $ids);
    }

    public function testBetweenOnAnEpochField(): void
    {
        // 2024-02-01 00:00:00 UTC .. 2024-03-01 00:00:00 UTC
        $ids = $this->matching(
            ['created[]1706745600&&1709251200'],
            ['created' => ['[]']],
            ['created' => Filter::buildDateTimeEpochField('e.created')]
        );

        $this->assertSame([2], $ids);
    }

    public function testBetweenBuiltWithoutASameFieldOperatorAndsItsBounds(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeBetween('id', [2, 3]));
        $query = $this->invitations();
        $filter->apply2Query($query, ['id' => 'e.id']);
        $ids = $this->ids($query);
        sort($ids);

        $this->assertSame([2, 3], $ids);
    }

    public function testStrictBetweenBuiltWithoutASameFieldOperatorAndsItsBounds(): void
    {
        $filter = new Filter();
        $filter->addFilterCondition(FilterElement::makeBetweenStrict('id', [1, 3]));
        $query = $this->invitations();
        $filter->apply2Query($query, ['id' => 'e.id']);

        $this->assertSame([2], $this->ids($query));
    }

    public function testBooleanField(): void
    {
        $ids = $this->matching(
            ['is_accepted==true'],
            ['is_accepted' => ['==']],
            ['is_accepted' => Filter::buildBooleanField('e.is_accepted')]
        );

        $this->assertSame([1], $ids);
    }

    public function testFieldsWithoutMappingAreIgnored(): void
    {
        $ids = $this->matching(['unmapped==1'], ['unmapped' => ['==']], []);

        $this->assertSame([1, 2, 3], $ids);
    }
}

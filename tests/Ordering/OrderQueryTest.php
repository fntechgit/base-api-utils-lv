<?php namespace Tests\Ordering;

use Tests\DoctrineTestCase;
use utils\OrderParser;

/**
 * Applies orderings to a Doctrine QueryBuilder and checks the row order.
 * See DoctrineTestCase for the seeded data.
 */
final class OrderQueryTest extends DoctrineTestCase
{
    public function testOrdersByPlainFields(): void
    {
        $query = $this->invitations();

        OrderParser::parse('-last_name,+id', ['last_name', 'id'])
            ->apply2Query($query, ['last_name' => 'e.last_name', 'id' => 'e.id']);

        $this->assertSame([2, 1, 3], $this->ids($query));
    }

    public function testOrdersByACaseExpressionThroughAHiddenSelect(): void
    {
        $query = $this->invitations();

        OrderParser::parse('+has_hash,+id', ['has_hash', 'id'])->apply2Query($query, [
            'has_hash' => 'CASE WHEN e.hash IS NULL THEN 1 ELSE 0 END',
            'id' => 'e.id',
        ]);

        $this->assertStringContainsString('AS HIDDEN ORD_0', $query->getDQL());
        $this->assertSame([1, 3, 2], $this->ids($query));
    }

    public function testOrdersByAnAggregateGroupingTheSelectedEntity(): void
    {
        $query = $this->invitations()->leftJoin('e.tags', 't');

        OrderParser::parse('-tags_count,+id', ['tags_count', 'id'])->apply2Query($query, [
            'tags_count' => 'COUNT(t.id)',
            'id' => 'e.id',
        ]);

        $this->assertSame([3, 1, 2], $this->ids($query));
    }
}

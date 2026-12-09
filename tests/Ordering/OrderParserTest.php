<?php namespace Tests\Ordering;

use models\exceptions\ValidationException;
use Tests\TestCase;
use utils\OrderParser;

final class OrderParserTest extends TestCase
{
    private const Mappings = ['name' => 't.Name', 'id' => 't.ID', 'created' => 't.Created'];

    public function testParsesDirections(): void
    {
        $order = OrderParser::parse('+name,-id,created', ['name', 'id', 'created']);

        $this->assertSame(
            ' ORDER BY t.Name ASC, t.ID DESC, t.Created ASC',
            $order->toRawSQL(self::Mappings)
        );
    }

    public function testFieldsAreTrimmed(): void
    {
        $order = OrderParser::parse(' name , -id ', ['name', 'id']);

        $this->assertSame(' ORDER BY t.Name ASC, t.ID DESC', $order->toRawSQL(self::Mappings));
    }

    public function testFieldsThatAreNotAllowedRaiseAValidationException(): void
    {
        $this->expectException(ValidationException::class);

        OrderParser::parse('-secret', ['name']);
    }

    public function testHasAndRemoveOrder(): void
    {
        $order = OrderParser::parse('+name,-id', ['name', 'id']);

        $this->assertTrue($order->hasOrder('name'));
        $this->assertFalse($order->hasOrder('created'));

        $this->assertTrue($order->removeOrder('name'));
        $this->assertFalse($order->removeOrder('name'));
        $this->assertFalse($order->hasOrder('name'));
        $this->assertSame(' ORDER BY t.ID DESC', $order->toRawSQL(self::Mappings));
    }
}

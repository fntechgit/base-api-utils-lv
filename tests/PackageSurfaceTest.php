<?php namespace Tests;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * The class names below are the public surface host applications import.
 */
final class PackageSurfaceTest extends TestCase
{
    public static function publicNames(): array
    {
        $names = [
            // filters
            'utils\AbstractFilterElement',
            'utils\Filter',
            'utils\FilterElement',
            'utils\FilterMapping',
            'utils\FilterParser',
            'utils\FilterParserException',
            'utils\FiltersParams',
            'utils\IQueryApplyable',
            'utils\PunnyCodeHelper',
            'models\exceptions\ValidationException',
        ];

        return array_combine($names, array_map(static fn(string $name) => [$name], $names));
    }

    #[DataProvider('publicNames')]
    public function testPublicNameIsAutoloadable(string $name): void
    {
        $this->assertTrue(class_exists($name) || interface_exists($name), "$name is not autoloadable");
    }
}

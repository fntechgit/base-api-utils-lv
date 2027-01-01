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
            // filter mappings
            'utils\DoctrineCaseFilterMapping',
            'utils\DoctrineCollectionFieldsFilterMapping',
            'utils\DoctrineFilterMapping',
            'utils\DoctrineHavingFilterMapping',
            'utils\DoctrineInFilterMapping',
            'utils\DoctrineInstanceOfFilterMapping',
            'utils\DoctrineJoinFilterMapping',
            'utils\DoctrineLeftJoinFilterMapping',
            'utils\DoctrineNotInFilterMapping',
            'utils\DoctrineSwitchFilterMapping',
            'utils\SQLInFilterMapping',
            'utils\SQLInstanceOfFilterMapping',
            'utils\SQLNotInFilterMapping',
            'utils\SQLRawFilterMapping',
            'utils\SQLSwitchFilterMapping',
            // ordering
            'utils\Order',
            'utils\OrderElement',
            'utils\OrderParser',
            'utils\OrderParserException',
            // pagination
            'utils\PagingConstants',
            'utils\PagingInfo',
            'utils\PagingResponse',
            'libs\utils\PaginationValidationRules',
            'Libs\ModelSerializers\IModelSerializable',
            'Libs\ModelSerializers\IModelSerializer',
            'Libs\ModelSerializers\ISerializerRegistry',
            // utils
            'libs\utils\TextUtils',
            'libs\utils\JsonUtils',
            'libs\utils\HTMLCleaner',
            'Libs\Utils\Doctrine\EscapingQuoteStrategy',
            // transactions
            'libs\utils\ITransactionService',
            'services\utils\DoctrineTransactionService',
            'services\utils\AmbiguousCommitException',
            // queue worker
            'Libs\Utils\Queue\DoctrineWorker',
            'Libs\Utils\Queue\DoctrineWorkCommand',
            'Libs\Utils\Queue\DoctrineWorkerServiceProvider',
            // serializers
            'libs\oauth2\IBaseResourceServerContext',
            'Libs\ModelSerializers\AbstractSerializer',
            'Libs\ModelSerializers\IExpandSerializer',
            'Libs\ModelSerializers\One2ManyExpandSerializer',
            'Libs\ModelSerializers\Many2OneExpandSerializer',
            'Libs\ModelSerializers\SerializerUtils',
        ];

        return array_combine($names, array_map(static fn(string $name) => [$name], $names));
    }

    #[DataProvider('publicNames')]
    public function testPublicNameIsAutoloadable(string $name): void
    {
        $this->assertTrue(class_exists($name) || interface_exists($name), "$name is not autoloadable");
    }
}

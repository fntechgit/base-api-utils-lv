<?php namespace Tests\SerializationFixtures;

use libs\oauth2\IBaseResourceServerContext;
use Libs\ModelSerializers\ISerializerRegistry;

/**
 * Stands in for the application's registry: picks a serializer by entity class and type, falls back
 * to the public one, and records every lookup.
 */
final class FakeRegistry implements ISerializerRegistry
{
    /** @var array<int, array{0: string, 1: string}> */
    public array $lookups = [];

    private const Map = [
        Speaker::class => [self::SerializerType_Public => SpeakerSerializer::class],
        Company::class => [
            self::SerializerType_Public => CompanySerializer::class,
            'ADMIN'                     => CompanyAdminSerializer::class,
        ],
        Talk::class    => [self::SerializerType_Public => TalkSerializer::class],
    ];

    public function __construct(private IBaseResourceServerContext $context)
    {
    }

    public function getSerializer($object, $type = self::SerializerType_Public)
    {
        $this->lookups[] = [get_class($object), $type];
        $types = self::Map[get_class($object)];
        $class = $types[$type] ?? $types[self::SerializerType_Public];

        return new $class($object, $this->context);
    }
}

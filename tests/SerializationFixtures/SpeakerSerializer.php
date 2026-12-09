<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\AbstractSerializer;
use Libs\ModelSerializers\Many2OneExpandSerializer;
use Libs\ModelSerializers\One2ManyExpandSerializer;

class SpeakerSerializer extends AbstractSerializer
{
    protected static $array_mappings = [
        'Id'        => 'id:json_int',
        'FirstName' => 'first_name:json_string',
        'Email'     => 'email:json_obfuscated_email',
        'Active'    => 'active:json_boolean',
        'Created'   => 'created:datetime_epoch',
        'Rate'      => 'rate:json_float',
        'Price'     => 'price:json_money:3',
        'Color'     => 'color:json_color',
        'PicUrl'    => 'pic_url:json_url',
        'Tags'      => 'tags:json_string_array',
        'CompanyId' => 'company_id:json_int',
    ];

    protected static $allowed_relations = ['talks'];

    protected static $expand_mappings = [
        'company' => [
            'type'               => One2ManyExpandSerializer::class,
            'original_attribute' => 'company_id',
            'getter'             => 'getCompany',
            'has'                => 'hasCompany',
        ],
        'company_admin' => [
            'type'               => One2ManyExpandSerializer::class,
            'original_attribute' => 'company_id',
            'attribute'          => 'company',
            'getter'             => 'getCompany',
            'has'                => 'hasCompany',
            'serializer_type'    => 'ADMIN',
        ],
        'talks' => [
            'type'                   => Many2OneExpandSerializer::class,
            'getter'                 => 'getTalks',
            'test_rule'              => self::class . '::isSpeakerActive',
            'should_skip_rule'       => self::class . '::skipUnpublished',
            'should_verify_relation' => true,
        ],
    ];

    public static function isSpeakerActive(Speaker $speaker): bool
    {
        return $speaker->isActive();
    }

    public static function skipUnpublished(Talk $talk, array $params): bool
    {
        return ($params['published_only'] ?? false) && !$talk->isPublished();
    }
}

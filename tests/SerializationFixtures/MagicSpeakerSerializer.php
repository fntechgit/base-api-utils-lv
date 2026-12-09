<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\AbstractSerializer;

class MagicSpeakerSerializer extends AbstractSerializer
{
    protected static $array_mappings = [
        'Id'       => 'id:json_int',
        'Nickname' => 'nickname:json_string',
    ];
}

<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\AbstractSerializer;

class TalkSerializer extends AbstractSerializer
{
    protected static $array_mappings = [
        'Id'    => 'id:json_int',
        'Title' => 'title:json_string',
    ];
}

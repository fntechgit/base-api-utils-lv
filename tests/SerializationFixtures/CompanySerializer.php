<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\AbstractSerializer;

class CompanySerializer extends AbstractSerializer
{
    protected static $array_mappings = [
        'Id'   => 'id:json_int',
        'Name' => 'name:json_string',
    ];
}

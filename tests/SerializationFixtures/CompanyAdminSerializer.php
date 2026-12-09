<?php namespace Tests\SerializationFixtures;

class CompanyAdminSerializer extends CompanySerializer
{
    protected static $array_mappings = [
        'Revenue' => 'revenue:json_money',
    ];
}

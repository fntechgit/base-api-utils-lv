<?php namespace Tests\SerializationFixtures;

/**
 * Adds mappings and relations to SpeakerSerializer's, including a getter that throws and an attribute
 * with no getter at all.
 */
class SpeakerAdminSerializer extends SpeakerSerializer
{
    protected static $array_mappings = [
        'ContactEmail' => 'contact_email:json_null_email',
        'Broken'       => 'broken:json_string',
        'Missing'      => 'missing:json_int',
    ];

    protected static $allowed_fields = ['id', 'first_name', 'contact_email', 'broken', 'missing'];

    protected static $allowed_relations = ['notes'];
}

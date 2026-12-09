<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\IModelSerializable;

/**
 * Serves getNickname() through __call, as the entities whose getters come from a trait's __call do.
 */
class MagicSpeaker implements IModelSerializable
{
    public function getId(): int
    {
        return 9;
    }

    public function __call(string $name, array $arguments)
    {
        if ($name === 'getNickname') return 'neo';
        throw new \BadMethodCallException($name);
    }
}

<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\IModelSerializable;

class Talk implements IModelSerializable
{
    public function __construct(private int $id, private string $title, private bool $published = true)
    {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function isPublished(): bool
    {
        return $this->published;
    }
}

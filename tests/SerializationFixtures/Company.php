<?php namespace Tests\SerializationFixtures;

use Libs\ModelSerializers\IModelSerializable;

class Company implements IModelSerializable
{
    public function __construct(private int $id, private string $name, private float $revenue = 0.0)
    {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getRevenue(): float
    {
        return $this->revenue;
    }
}

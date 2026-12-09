<?php namespace Tests\SerializationFixtures;

use DateTime;
use Libs\ModelSerializers\IModelSerializable;

class Speaker implements IModelSerializable
{
    /**
     * @param iterable $talks an array, a collection or a generator of Talk
     */
    public function __construct(
        private int $id,
        private string $first_name,
        private string $email = 'john.doe@example.com',
        private bool $active = true,
        private ?DateTime $created = null,
        private float $rate = 0.0,
        private float $price = 0.0,
        private ?string $color = null,
        private ?string $pic_url = null,
        private array $tags = [],
        private ?Company $company = null,
        private iterable $talks = [],
    ) {
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getFirstName(): string
    {
        return $this->first_name;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function getContactEmail(): string
    {
        return $this->email;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function getCreated(): ?DateTime
    {
        return $this->created;
    }

    public function getRate(): float
    {
        return $this->rate;
    }

    public function getPrice(): float
    {
        return $this->price;
    }

    public function getColor(): ?string
    {
        return $this->color;
    }

    public function getPicUrl(): ?string
    {
        return $this->pic_url;
    }

    public function getTags(): array
    {
        return $this->tags;
    }

    public function getCompany(): ?Company
    {
        return $this->company;
    }

    public function hasCompany(): bool
    {
        return !is_null($this->company);
    }

    public function getCompanyId(): ?int
    {
        return $this->company?->getId();
    }

    public function getTalks(): iterable
    {
        return $this->talks;
    }

    public function getBroken(): string
    {
        throw new \RuntimeException('broken getter');
    }
}

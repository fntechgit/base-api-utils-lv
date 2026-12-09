<?php namespace Tests\Fixtures;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'tags')]
class Tag
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string')]
    private string $tag;

    public function __construct(int $id, string $tag)
    {
        $this->id = $id;
        $this->tag = $tag;
    }

    public function getId(): int
    {
        return $this->id;
    }
}

<?php namespace Tests\Fixtures;

use DateTime;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'invitations')]
class Invitation
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string')]
    private string $email;

    #[ORM\Column(type: 'string')]
    private string $first_name;

    #[ORM\Column(type: 'string')]
    private string $last_name;

    #[ORM\Column(type: 'string', nullable: true)]
    private ?string $hash;

    #[ORM\Column(type: 'boolean')]
    private bool $is_accepted;

    #[ORM\Column(type: 'datetime')]
    private DateTime $created;

    #[ORM\ManyToOne(targetEntity: Summit::class)]
    #[ORM\JoinColumn(name: 'summit_id', referencedColumnName: 'id')]
    private Summit $summit;

    #[ORM\ManyToMany(targetEntity: Tag::class)]
    #[ORM\JoinTable(name: 'invitation_tags')]
    private Collection $tags;

    public function __construct(
        int $id,
        string $email,
        string $first_name,
        string $last_name,
        ?string $hash,
        bool $is_accepted,
        DateTime $created,
        Summit $summit,
        array $tags
    ) {
        $this->id = $id;
        $this->email = $email;
        $this->first_name = $first_name;
        $this->last_name = $last_name;
        $this->hash = $hash;
        $this->is_accepted = $is_accepted;
        $this->created = $created;
        $this->summit = $summit;
        $this->tags = new ArrayCollection($tags);
    }

    public function getId(): int
    {
        return $this->id;
    }
}

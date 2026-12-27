<?php namespace Tests\Repositories\Entities;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Tests\Repositories\RepoMemberRepository;

#[ORM\Entity(repositoryClass: RepoMemberRepository::class)]
#[ORM\Table(name: 'repo_member')]
class RepoMember
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(type: 'string', length: 64)]
    private string $email;

    #[ORM\Column(type: 'string', length: 64)]
    private string $first_name;

    #[ORM\Column(type: 'string', length: 64)]
    private string $last_name;

    #[ORM\ManyToOne(targetEntity: RepoCompany::class)]
    #[ORM\JoinColumn(name: 'company_id', referencedColumnName: 'id', nullable: true)]
    private ?RepoCompany $company;

    #[ORM\ManyToMany(targetEntity: RepoTag::class)]
    #[ORM\JoinTable(name: 'repo_member_tags')]
    private Collection $tags;

    public function __construct(int $id, string $email, string $first_name, string $last_name, ?RepoCompany $company, array $tags = [])
    {
        $this->id = $id;
        $this->email = $email;
        $this->first_name = $first_name;
        $this->last_name = $last_name;
        $this->company = $company;
        $this->tags = new ArrayCollection($tags);
    }

    public function getId(): int
    {
        return $this->id;
    }

    public function getFirstName(): string
    {
        return $this->first_name;
    }

    public function getCompany(): ?RepoCompany
    {
        return $this->company;
    }
}

<?php namespace Tests\QuoteFixtures;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Table, column, join column and join table names that are reserved SQL keywords (order, group, limit, index, select).
 */
#[ORM\Entity]
#[ORM\Table(name: 'order')]
class Order
{
    #[ORM\Id]
    #[ORM\Column(type: 'integer')]
    private int $id;

    #[ORM\Column(name: 'group', type: 'string')]
    private string $group;

    #[ORM\Column(type: 'string')]
    private string $name;

    // the column name is reserved, the property name is not
    #[ORM\Column(name: 'limit', type: 'integer')]
    private int $quantity = 1;

    #[ORM\ManyToOne(targetEntity: Customer::class)]
    #[ORM\JoinColumn(name: 'index', referencedColumnName: 'id')]
    private Customer $customer;

    #[ORM\ManyToMany(targetEntity: Customer::class)]
    #[ORM\JoinTable(name: 'select')]
    #[ORM\JoinColumn(name: 'order_id', referencedColumnName: 'id')]
    #[ORM\InverseJoinColumn(name: 'customer_id', referencedColumnName: 'id')]
    private Collection $watchers;

    public function __construct(int $id, string $group, string $name, Customer $customer)
    {
        $this->id = $id;
        $this->group = $group;
        $this->name = $name;
        $this->customer = $customer;
        $this->watchers = new ArrayCollection();
    }

    public function addWatcher(Customer $customer): void
    {
        $this->watchers->add($customer);
    }

    public function getGroup(): string
    {
        return $this->group;
    }

    public function getQuantity(): int
    {
        return $this->quantity;
    }

    public function getCustomer(): Customer
    {
        return $this->customer;
    }

    public function getWatchers(): Collection
    {
        return $this->watchers;
    }
}

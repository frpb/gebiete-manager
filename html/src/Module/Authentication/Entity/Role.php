<?php

namespace App\Module\Authentication\Entity;

use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'ausr_role')]
#[ORM\UniqueConstraint(name: 'uniq_ausr_role_name', fields: ['name'])]
class Role
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'rol_rolid')]
    private ?int $id = null;

    #[ORM\Column(name: 'rol_name', length: 64)]
    private string $name;

    public function __construct(string $name)
    {
        if (!preg_match('/^ROLE_[A-Z0-9_]+$/', $name)) {
            throw new \InvalidArgumentException('Role names must use the ROLE_* format.');
        }

        $this->name = $name;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }
}
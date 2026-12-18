<?php

namespace App\Module\Product\Entity;

use App\Module\Product\Repository\ProductRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Pflegbares Produkt (Stammdaten), z. B. OEC08. Partner können Produkte ausschließen (Produktausschluss).
 */
#[ORM\Entity(repositoryClass: ProductRepository::class)]
#[ORM\Table(name: 'sprd_product')]
#[UniqueEntity(fields: ['code'], message: 'Dieses Produkt gibt es bereits.')]
class Product
{
    /** Produktcode, z. B. OEC08 – zugleich Primärschlüssel. */
    #[ORM\Id]
    #[ORM\Column(name: 'prd_code', length: 10)]
    #[Assert\NotBlank(message: 'Bitte einen Produktcode angeben.')]
    #[Assert\Regex(pattern: '/^[A-Z0-9]{1,10}$/', message: 'Der Produktcode muss 1 bis 10 Zeichen lang sein (Buchstaben/Ziffern), z. B. OEC08.')]
    private string $code = '';

    #[ORM\Column(name: 'prd_name', length: 100, nullable: true)]
    #[Assert\Length(max: 100, maxMessage: 'Die Bezeichnung darf höchstens {{ limit }} Zeichen lang sein.')]
    private ?string $name = null;

    /** Reihenfolge in Listen und Auswahl (kleinere Zahl zuerst). */
    #[ORM\Column(name: 'prd_sort', options: ['default' => 0])]
    #[Assert\NotNull(message: 'Bitte eine Reihenfolge angeben.')]
    private ?int $sortOrder = 0;

    /** Deaktivierte (alte) Produkte stehen in osl_gebiete überall auf 0 (nicht angeboten). */
    #[ORM\Column(name: 'prd_active', options: ['default' => true])]
    private bool $active = true;

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Nur für neue Produkte: der Code ist Primärschlüssel und kann danach nicht mehr geändert werden.
     */
    public function setCode(?string $code): self
    {
        $this->code = strtoupper(trim((string) $code));

        return $this;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $name = trim((string) $name);
        $this->name = '' === $name ? null : $name;

        return $this;
    }

    public function getSortOrder(): ?int
    {
        return $this->sortOrder;
    }

    public function setSortOrder(?int $sortOrder): self
    {
        $this->sortOrder = $sortOrder;

        return $this;
    }

    /**
     * Anzeige, z. B. "OEC08" oder "OEC08 – Bezeichnung".
     */
    public function getLabel(): string
    {
        return null !== $this->name ? sprintf('%s – %s', $this->code, $this->name) : $this->code;
    }

    public function __toString(): string
    {
        return $this->getLabel();
    }
}

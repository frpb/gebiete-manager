<?php

namespace App\Module\Hub\Entity;

use App\Module\Hub\Repository\HubRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Pflegbarer Hub (Stammdaten), z. B. ZUB = Zentralhub I. Partner nehmen an einem oder mehreren Hubs teil.
 */
#[ORM\Entity(repositoryClass: HubRepository::class)]
#[ORM\Table(name: 'shub_hub')]
#[UniqueEntity(fields: ['code'], message: 'Diesen Hub gibt es bereits.')]
class Hub
{
    /** Kürzel, z. B. ZUB – zugleich Primärschlüssel. */
    #[ORM\Id]
    #[ORM\Column(name: 'hub_code', length: 5)]
    #[Assert\NotBlank(message: 'Bitte ein Kürzel angeben.')]
    #[Assert\Regex(pattern: '/^[A-Z0-9]{1,5}$/', message: 'Das Kürzel muss 1 bis 5 Zeichen lang sein (Buchstaben/Ziffern), z. B. ZUB.')]
    private string $code = '';

    #[ORM\Column(name: 'hub_name', length: 100)]
    #[Assert\NotBlank(message: 'Bitte einen Namen angeben.')]
    #[Assert\Length(max: 100, maxMessage: 'Der Name darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $name = '';

    /** Reihenfolge, z. B. der Spalten in der Partnerliste (kleinere Zahl zuerst). */
    #[ORM\Column(name: 'hub_sort', options: ['default' => 0])]
    #[Assert\NotNull(message: 'Bitte eine Reihenfolge angeben.')]
    private ?int $sortOrder = 0;

    /** Standort für die Karte: Breitengrad (WGS84), optional; nur zusammen mit dem Längengrad. */
    #[ORM\Column(name: 'hub_lat', type: 'decimal', precision: 9, scale: 6, nullable: true)]
    #[Assert\Range(min: -90, max: 90, notInRangeMessage: 'Der Breitengrad muss zwischen {{ min }} und {{ max }} liegen.')]
    private ?string $latitude = null;

    /** Standort für die Karte: Längengrad (WGS84), optional. */
    #[ORM\Column(name: 'hub_lng', type: 'decimal', precision: 9, scale: 6, nullable: true)]
    #[Assert\Range(min: -180, max: 180, notInRangeMessage: 'Der Längengrad muss zwischen {{ min }} und {{ max }} liegen.')]
    private ?string $longitude = null;

    public function getLatitude(): ?float
    {
        return null !== $this->latitude ? (float) $this->latitude : null;
    }

    public function setLatitude(?float $latitude): self
    {
        $this->latitude = null !== $latitude ? number_format($latitude, 6, '.', '') : null;

        return $this;
    }

    public function getLongitude(): ?float
    {
        return null !== $this->longitude ? (float) $this->longitude : null;
    }

    public function setLongitude(?float $longitude): self
    {
        $this->longitude = null !== $longitude ? number_format($longitude, 6, '.', '') : null;

        return $this;
    }

    public function hasLocation(): bool
    {
        return null !== $this->latitude && null !== $this->longitude;
    }

    #[Assert\Callback]
    public function validateLocation(\Symfony\Component\Validator\Context\ExecutionContextInterface $context): void
    {
        if ((null === $this->latitude) !== (null === $this->longitude)) {
            $context->buildViolation('Bitte Breiten- und Längengrad angeben (oder beide leer lassen).')
                ->atPath(null === $this->latitude ? 'latitude' : 'longitude')
                ->addViolation();
        }
    }

    public function getCode(): string
    {
        return $this->code;
    }

    /**
     * Nur für neue Hubs: das Kürzel ist Primärschlüssel und kann danach nicht mehr geändert werden.
     */
    public function setCode(?string $code): self
    {
        $this->code = strtoupper(trim((string) $code));

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $this->name = trim((string) $name);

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
     * Anzeige, z. B. "ZUB – Zentralhub I".
     */
    public function getLabel(): string
    {
        return sprintf('%s – %s', $this->code, $this->name);
    }

    public function __toString(): string
    {
        return $this->getLabel();
    }
}

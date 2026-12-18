<?php

namespace App\Module\Country\Entity;

use App\Module\Country\Repository\CountryRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Pflegbares Land (Stammdaten), z. B. für die Zonen.
 */
#[ORM\Entity(repositoryClass: CountryRepository::class)]
#[ORM\Table(name: 'scnt_country')]
#[UniqueEntity(fields: ['code'], message: 'Dieses Land ist bereits angelegt.')]
class Country
{
    /** ISO-3166-1-Alpha-2-Code, z. B. DE – zugleich Primärschlüssel. */
    #[ORM\Id]
    #[ORM\Column(name: 'cnt_code', length: 2)]
    #[Assert\NotBlank(message: 'Bitte ein Land wählen.')]
    #[Assert\Regex(pattern: '/^[A-Z]{2}$/', message: 'Der Ländercode muss aus 2 Buchstaben bestehen.')]
    private string $code = '';

    #[ORM\Column(name: 'cnt_name', length: 100)]
    #[Assert\NotBlank(message: 'Bitte einen Namen angeben.')]
    #[Assert\Length(max: 100, maxMessage: 'Der Name darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $name = '';

    /** Internationales Kfz-Länderkennzeichen, z. B. D, A, CH (1–3 Buchstaben); leer = keins hinterlegt. */
    #[ORM\Column(name: 'cnt_plate_code', length: 3, nullable: true)]
    #[Assert\Regex(pattern: '/^[A-Z]{1,3}$/', message: 'Das Länderkennzeichen besteht aus 1 bis 3 Buchstaben, z. B. D oder CH.')]
    private ?string $plateCode = null;

    /** Deaktivierte Länder stehen bei Zonen und Partnern nicht mehr zur Auswahl. */
    #[ORM\Column(name: 'cnt_active', options: ['default' => true])]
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
     * Nur für neue Länder: der Code ist Primärschlüssel und kann danach nicht mehr geändert werden.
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

    public function getPlateCode(): ?string
    {
        return $this->plateCode;
    }

    public function setPlateCode(?string $plateCode): self
    {
        $plateCode = strtoupper(trim((string) $plateCode));
        $this->plateCode = '' === $plateCode ? null : $plateCode;

        return $this;
    }

    /**
     * Anzeige in Auswahllisten, z. B. "Deutschland (DE)".
     */
    public function getLabel(): string
    {
        return sprintf('%s (%s)', $this->name, $this->code);
    }

    public function __toString(): string
    {
        return $this->getLabel();
    }
}

<?php

namespace App\Module\InternationalZone\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Internationale Zone: PLZ-Bereich eines Landes mit Zonennummer. Es gibt nur einen aktuellen Stand (gültig bis leer);
 * beim Anlegen einer Zonen-Version wird er mit deren Datum in "gültig bis" gesichert (versteckt).
 * Entspricht der Alt-Tabelle mit ZON_STAID, ZON_PLZSTART, ZON_PLZEND und ZON_ZONE
 * (ZON_VALID, ZON_ADRID_KOOP und ZON_ADRID_PARTNER werden nicht übernommen).
 *
 * Das Land ist bewusst kein Verweis auf die Länderliste: Hier stehen auch Länder (z. B. NO, SE, FI),
 * die es dort nicht gibt.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sizo_international_zone')]
#[ORM\Index(name: 'idx_sizo_international_zone_lookup', columns: ['izo_cntcode', 'izo_valid_to'])]
class InternationalZone
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'izo_id')]
    private ?int $id = null;

    /** ZON_STAID: Ländercode, z. B. PL. */
    #[ORM\Column(name: 'izo_cntcode', length: 2)]
    #[Assert\NotBlank(message: 'Bitte ein Land angeben.')]
    #[Assert\Regex(pattern: '/^[A-Z]{2}$/', message: 'Das Land ist ein Kürzel aus 2 Buchstaben, z. B. PL.')]
    private string $countryCode = '';

    /** ZON_PLZSTART: Text, damit führende Nullen erhalten bleiben (z. B. 00000). */
    #[ORM\Column(name: 'izo_zip_from', length: 10)]
    #[Assert\NotBlank(message: 'Bitte eine PLZ angeben.')]
    #[Assert\Regex(pattern: '/^[0-9A-Z]{1,10}$/', message: 'Die PLZ darf nur Ziffern und Buchstaben enthalten (höchstens 10).')]
    private string $zipFrom = '';

    /** ZON_PLZEND */
    #[ORM\Column(name: 'izo_zip_to', length: 10)]
    #[Assert\NotBlank(message: 'Bitte eine PLZ angeben.')]
    #[Assert\Regex(pattern: '/^[0-9A-Z]{1,10}$/', message: 'Die PLZ darf nur Ziffern und Buchstaben enthalten (höchstens 10).')]
    private string $zipTo = '';

    /** ZON_ZONE */
    #[ORM\Column(name: 'izo_zone')]
    #[Assert\NotNull(message: 'Bitte eine Zone angeben.')]
    #[Assert\PositiveOrZero(message: 'Die Zone muss eine Zahl ab 0 sein.')]
    private ?int $zone = null;

    /**
     * Version wie bei den Zonen: leer = aktueller, bearbeitbarer Stand; ein Datum = gesicherte Version
     * (wird beim Anlegen einer Zonen-Version geschrieben, in der Oberfläche nicht angezeigt).
     */
    #[ORM\Column(name: 'izo_valid_to', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    /**
     * "PLZ bis" darf nicht vor "PLZ von" liegen. Verglichen wird nur bei gleich langen PLZ aus Ziffern
     * (sonst ist die Reihenfolge nicht eindeutig).
     */
    #[Assert\Callback]
    public function validateRange(ExecutionContextInterface $context): void
    {
        if (ctype_digit($this->zipFrom) && ctype_digit($this->zipTo)
            && strlen($this->zipFrom) === strlen($this->zipTo) && $this->zipTo < $this->zipFrom) {
            $context->buildViolation('„PLZ bis“ liegt vor „PLZ von“.')->atPath('zipTo')->addViolation();
        }
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    public function setCountryCode(?string $countryCode): self
    {
        $this->countryCode = strtoupper(trim((string) $countryCode));

        return $this;
    }

    public function getZipFrom(): string
    {
        return $this->zipFrom;
    }

    public function setZipFrom(?string $zipFrom): self
    {
        $this->zipFrom = strtoupper(trim((string) $zipFrom));

        return $this;
    }

    public function getZipTo(): string
    {
        return $this->zipTo;
    }

    public function setZipTo(?string $zipTo): self
    {
        $this->zipTo = strtoupper(trim((string) $zipTo));

        return $this;
    }

    public function getZone(): ?int
    {
        return $this->zone;
    }

    public function setZone(?int $zone): self
    {
        $this->zone = $zone;

        return $this;
    }

    public function getValidTo(): ?\DateTimeImmutable
    {
        return $this->validTo;
    }

    /** Kurzbezeichnung für Meldungen, z. B. "PL 73000–73999". */
    public function getLabel(): string
    {
        return sprintf('%s %s–%s', $this->countryCode, $this->zipFrom, $this->zipTo);
    }

    /** Für "Kopieren": gleiche Werte, neue Zeile. */
    public function copy(): self
    {
        $copy = clone $this;
        $copy->id = null;

        return $copy;
    }
}

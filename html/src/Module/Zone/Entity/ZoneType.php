<?php

namespace App\Module\Zone\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * Zonentyp (z. B. Zustellung, Abholung). Bestimmt Beschriftung und Format des Werts der zugehörigen Zonen.
 */
#[ORM\Entity]
#[ORM\Table(name: 'szon_zone_type')]
#[ORM\UniqueConstraint(name: 'uniq_szon_zone_type_code', fields: ['code'])]
class ZoneType
{
    /** Wert ist eine Laufzeit in ganzen Stunden. */
    public const FORMAT_HOURS = 'HOURS';

    /** Wert ist das Kürzel (1–5 Zeichen) eines Systempartners. */
    public const FORMAT_PARTNER = 'PARTNER';

    /** Wert sind Produkte aus der Produktliste (fester Verweis, Eingabe mit | getrennt, z. B. OEC08|OEC12). */
    public const FORMAT_PRODUCT = 'PRODUCT';

    /** Wert ist freier Text. */
    public const FORMAT_TEXT = 'TEXT';

    /** Fachlicher Schlüssel, z. B. OSL-LAUFZ-DELIVERY. */
    #[ORM\Id]
    #[ORM\Column(name: 'zty_ztyid', length: 32)]
    private string $id;

    #[ORM\Column(name: 'zty_code', length: 32)]
    private string $code;

    #[ORM\Column(name: 'zty_label', length: 64)]
    private string $label;

    /** Beschreibung, wird in der Zonenliste als Überschrift angezeigt. */
    #[ORM\Column(name: 'zty_description', length: 255, nullable: true)]
    private ?string $description = null;

    /** Hinweis, wird in der Zonenliste klein und kursiv unter der Überschrift angezeigt. */
    #[ORM\Column(name: 'zty_notice', length: 500, nullable: true)]
    private ?string $notice = null;

    #[ORM\Column(name: 'zty_value_label', length: 64)]
    private string $valueLabel = 'Wert';

    #[ORM\Column(name: 'zty_value_placeholder', length: 64, nullable: true)]
    private ?string $valuePlaceholder = null;

    #[ORM\Column(name: 'zty_value_format', length: 16)]
    private string $valueFormat = self::FORMAT_TEXT;

    #[ORM\Column(name: 'zty_sort')]
    private int $sort = 0;

    /** @var Collection<int, Zone> */
    #[ORM\OneToMany(targetEntity: Zone::class, mappedBy: 'type')]
    private Collection $zones;

    public function __construct(string $id, string $code, string $label)
    {
        $this->id = strtoupper(trim($id));
        $this->code = strtoupper(trim($code));
        $this->label = $label;
        $this->zones = new ArrayCollection();
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(string $label): self
    {
        $this->label = $label;

        return $this;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): self
    {
        $description = null === $description ? null : trim($description);
        $this->description = '' === $description ? null : $description;

        return $this;
    }

    public function getNotice(): ?string
    {
        return $this->notice;
    }

    public function setNotice(?string $notice): self
    {
        $notice = null === $notice ? null : trim($notice);
        $this->notice = '' === $notice ? null : $notice;

        return $this;
    }

    /**
     * Überschrift für die Zonenliste: Beschreibung, ersatzweise die Bezeichnung.
     */
    public function getHeading(): string
    {
        return $this->description ?? $this->label;
    }

    public function getValueLabel(): string
    {
        return $this->valueLabel;
    }

    public function setValueLabel(string $valueLabel): self
    {
        $this->valueLabel = $valueLabel;

        return $this;
    }

    public function getValuePlaceholder(): ?string
    {
        return $this->valuePlaceholder;
    }

    public function setValuePlaceholder(?string $valuePlaceholder): self
    {
        $this->valuePlaceholder = $valuePlaceholder;

        return $this;
    }

    public function getValueFormat(): string
    {
        return $this->valueFormat;
    }

    public function setValueFormat(string $valueFormat): self
    {
        if (!in_array($valueFormat, [self::FORMAT_HOURS, self::FORMAT_PARTNER, self::FORMAT_PRODUCT, self::FORMAT_TEXT], true)) {
            throw new \InvalidArgumentException(sprintf('Unbekanntes Wertformat "%s".', $valueFormat));
        }

        $this->valueFormat = $valueFormat;

        return $this;
    }

    public function getSort(): int
    {
        return $this->sort;
    }

    public function setSort(int $sort): self
    {
        $this->sort = $sort;

        return $this;
    }

    /**
     * @return Collection<int, Zone>
     */
    public function getZones(): Collection
    {
        return $this->zones;
    }

    public function isHourType(): bool
    {
        return self::FORMAT_HOURS === $this->valueFormat;
    }

    public function isPartnerType(): bool
    {
        return self::FORMAT_PARTNER === $this->valueFormat;
    }

    public function isProductType(): bool
    {
        return self::FORMAT_PRODUCT === $this->valueFormat;
    }
}

<?php

namespace App\Module\Zone\Entity;

use App\Module\Country\Entity\Country;
use App\Module\Partner\Entity\Partner;
use App\Module\Product\Entity\Product;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

#[ORM\Entity]
#[ORM\Table(name: 'szon_zone')]
#[ORM\Index(name: 'idx_szon_zone_lookup', columns: ['zon_ztyid', 'zon_cntcode', 'zon_valid_from'])]
#[ORM\Index(name: 'idx_szon_zone_country', columns: ['zon_cntcode'])]
// Alle Versionen liegen in dieser Tabelle; fast jede Abfrage wählt zuerst den Stand (zon_valid_to, NULL = aktuell).
// Mit der Version vorne liest eine Abfrage nur die Zeilen ihres Standes – unabhängig davon, wie viele Versionen es gibt.
#[ORM\Index(name: 'idx_szon_zone_version', columns: ['zon_valid_to', 'zon_ztyid', 'zon_cntcode', 'zon_zip_from'])]
#[ORM\Index(name: 'idx_szon_zone_version_plz', columns: ['zon_valid_to', 'zon_cntcode', 'zon_zip_from'])]
class Zone
{
    public const DEFAULT_VALID_FROM = '2001-01-01';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'zon_zonid')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: ZoneType::class, inversedBy: 'zones')]
    #[ORM\JoinColumn(name: 'zon_ztyid', referencedColumnName: 'zty_ztyid', nullable: false)]
    private ZoneType $type;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'zon_cntcode', referencedColumnName: 'cnt_code', nullable: false)]
    private ?Country $country = null;

    #[ORM\Column(name: 'zon_zip_from', length: 10, nullable: true)]
    private ?string $zipFrom = null;

    #[ORM\Column(name: 'zon_zip_to', length: 10, nullable: true)]
    private ?string $zipTo = null;

    #[ORM\Column(name: 'zon_valid_from', type: 'date_immutable')]
    private ?\DateTimeImmutable $validFrom = null;

    /** NULL = aktuelle Version (bearbeitbar), gesetzt = abgeschlossene Version (nur lesen). */
    #[ORM\Column(name: 'zon_valid_to', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    /** Wert für Laufzeit- und Text-Typen; bei Partner-/Produkt-Typen leer (siehe $partner / $products). */
    #[ORM\Column(name: 'zon_value', length: 255, nullable: true)]
    private ?string $value = null;

    /** Systempartner bei Partner-Typen (Verteilergebiete): fester Verweis auf srel_partner.rel_id. */
    #[ORM\ManyToOne(targetEntity: Partner::class)]
    #[ORM\JoinColumn(name: 'zon_relid', referencedColumnName: 'rel_id', nullable: true)]
    private ?Partner $partner = null;

    /**
     * Ausgeschlossene Produkte bei Produkt-Typen (Produktausschluss): feste Verweise auf sprd_product
     * über die Zuordnungstabelle szon_zone_product. Ein Produkt in Verwendung kann nicht gelöscht werden.
     *
     * @var Collection<int, Product>
     */
    #[ORM\ManyToMany(targetEntity: Product::class)]
    #[ORM\JoinTable(name: 'szon_zone_product')]
    #[ORM\JoinColumn(name: 'zzp_zonid', referencedColumnName: 'zon_zonid', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'zzp_prdcode', referencedColumnName: 'prd_code', nullable: false)]
    #[ORM\OrderBy(['sortOrder' => 'ASC', 'code' => 'ASC'])]
    private Collection $products;

    public function __construct(ZoneType $type)
    {
        $this->type = $type;
        $this->validFrom = new \DateTimeImmutable('today');
        $this->products = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getType(): ZoneType
    {
        return $this->type;
    }

    public function setType(ZoneType $type): void
    {
        $this->type = $type;
    }

    public function getCountry(): ?Country
    {
        return $this->country;
    }

    public function setCountry(?Country $country): void
    {
        $this->country = $country;
    }

    public function getCountryCode(): string
    {
        return $this->country?->getCode() ?? '';
    }

    public function getZipFrom(): ?string
    {
        return $this->zipFrom;
    }

    public function setZipFrom(?string $zipFrom): void
    {
        $this->zipFrom = self::normalizeZip($zipFrom);
    }

    public function getZipTo(): ?string
    {
        return $this->zipTo;
    }

    public function setZipTo(?string $zipTo): void
    {
        $this->zipTo = self::normalizeZip($zipTo);
    }

    /**
     * Kurzbezeichnung für Meldungen, z. B. "DE 01067–01097" bzw. "DE 01099".
     */
    public function getLabel(): string
    {
        $label = trim(sprintf('%s %s', $this->getCountryCode(), $this->zipFrom ?? '–'));
        if (null !== $this->zipTo && $this->zipTo !== $this->zipFrom) {
            $label .= '–'.$this->zipTo;
        }

        return $label;
    }

    /**
     * Setzt den Standardzeitraum für neu angelegte und kopierte Einträge: gültig ab 01.01.2001,
     * gültig bis leer (aktuelle Version).
     */
    public function applyDefaultPeriod(): void
    {
        $this->validFrom = new \DateTimeImmutable(self::DEFAULT_VALID_FROM);
        $this->validTo = null;
    }

    public function getValidTo(): ?\DateTimeImmutable
    {
        return $this->validTo;
    }

    public function setValidTo(?\DateTimeImmutable $validTo): void
    {
        $this->validTo = $validTo;
    }

    /**
     * In der Zonenliste bearbeitbar sind nur aktuelle Versionen (gültig bis leer).
     */
    public function isEditable(): bool
    {
        return null === $this->validTo;
    }

    public function getValidFrom(): ?\DateTimeImmutable
    {
        return $this->validFrom;
    }

    public function setValidFrom(?\DateTimeImmutable $validFrom): void
    {
        $this->validFrom = $validFrom;
    }

    /**
     * Anzeigewert: bei Partner-Typen das aktuelle Kürzel des verknüpften Partners (ändert sich das Kürzel
     * beim Partner, zeigen alle Zonen automatisch das neue), sonst der gespeicherte Wert (z. B. Stunden).
     */
    public function getValue(): ?string
    {
        if ($this->isPartnerType() && null !== $this->partner) {
            return $this->partner->getShortName() ?? $this->partner->getName();
        }
        if ($this->isProductType() && !$this->products->isEmpty()) {
            // Produktcodes in gepflegter Reihenfolge, getrennt durch |, z. B. OEC08|OEC12.
            return implode('|', $this->getProductCodes());
        }

        return $this->value;
    }

    /**
     * Bei Partner-Typen nur die Eingabe (Kürzel); das Formular setzt daraus den Partner (setPartner()).
     */
    public function setValue(?string $value): void
    {
        $value = null === $value || '' === trim($value) ? null : trim($value);
        if (null !== $value && ($this->isPartnerType() || $this->isProductType())) {
            $value = strtoupper($value);
        }

        $this->value = $value;
    }

    public function getPartner(): ?Partner
    {
        return $this->partner;
    }

    /**
     * Verknüpft den Systempartner (Partner-Typen). zon_value bleibt dann leer – maßgeblich ist zon_relid.
     */
    public function setPartner(?Partner $partner): void
    {
        $this->partner = $partner;
        if (null !== $partner) {
            $this->value = null;
        }
    }

    private static function normalizeZip(?string $zip): ?string
    {
        $zip = null === $zip ? '' : trim($zip);

        return '' === $zip ? null : $zip;
    }

    public function isHourType(): bool
    {
        return $this->type->isHourType();
    }

    public function isPartnerType(): bool
    {
        return $this->type->isPartnerType();
    }

    public function isProductType(): bool
    {
        return $this->type->isProductType();
    }

    /**
     * @return Collection<int, Product>
     */
    public function getProducts(): Collection
    {
        return $this->products;
    }

    /**
     * @return list<string>
     */
    public function getProductCodes(): array
    {
        $products = $this->products->toArray();
        usort($products, static fn (Product $a, Product $b): int => [$a->getSortOrder(), $a->getCode()] <=> [$b->getSortOrder(), $b->getCode()]);

        return array_map(static fn (Product $product): string => $product->getCode(), $products);
    }

    /**
     * Ersetzt die ausgeschlossenen Produkte (Produkt-Typen). zon_value bleibt dann leer.
     *
     * @param iterable<Product> $products
     */
    public function setProducts(iterable $products): void
    {
        $this->products->clear();
        foreach ($products as $product) {
            if (!$this->products->contains($product)) {
                $this->products->add($product);
            }
        }
        if (!$this->products->isEmpty()) {
            $this->value = null;
        }
    }
}

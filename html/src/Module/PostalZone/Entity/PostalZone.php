<?php

namespace App\Module\PostalZone\Entity;

use App\Module\Country\Entity\Country;
use App\Module\Partner\Entity\Partner;
use App\Module\Product\Entity\Product;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;

/**
 * PLZ-Zuordnung: je Land und PLZ (eine Zeile, Orte zusammengefasst in pzo_ort; aus den Postleitzahlen der Post) die Werte der Zonentypen
 *   OSL-LAUFZ-DELIVERY (Laufzeit Zustellung), OSL-LAUFZ-PICKUP (Laufzeit Abholung), OSL-PROD (Produktausschluss),
 *   OSL-V-GEB (Verteilergebiet Zustellung) und OSL-AB-GEB (Verteilergebiet Abholung).
 *
 * Befüllt per Knopf aus einer Zonen-Version (PostalZoneTakeover), danach je Zeile pflegbar.
 * Unabhängig von den Zonen: Zonen und Downloads lesen diese Tabelle (noch) nicht.
 */
#[ORM\Entity]
#[ORM\Table(name: 'spzo_postal_zone')]
// Jede PLZ je Land genau einmal (Orte zusammengefasst in pzo_ort), siehe Version20261224100000.
#[ORM\UniqueConstraint(name: 'uniq_spzo_postal_zone_plz', columns: ['pzo_cntcode', 'pzo_plz'])]
#[ORM\Index(name: 'idx_spzo_postal_zone_ort', columns: ['pzo_ort'])]
class PostalZone
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'pzo_id')]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'pzo_cntcode', referencedColumnName: 'cnt_code', nullable: false)]
    private Country $country;

    #[ORM\Column(name: 'pzo_plz', length: 10)]
    private string $plz;

    /** Ortsname (ONAME der Post). */
    #[ORM\Column(name: 'pzo_ort', length: 60)]
    private string $ort;

    /** OSL-LAUFZ-DELIVERY: Laufzeit Zustellung in Stunden. */
    #[ORM\Column(name: 'pzo_delivery_hours', type: 'smallint', nullable: true)]
    private ?int $deliveryHours = null;

    /** OSL-LAUFZ-PICKUP: Laufzeit Abholung in Stunden. */
    #[ORM\Column(name: 'pzo_pickup_hours', type: 'smallint', nullable: true)]
    private ?int $pickupHours = null;

    /** OSL-V-GEB: Systempartner Zustellung. */
    #[ORM\ManyToOne(targetEntity: Partner::class)]
    #[ORM\JoinColumn(name: 'pzo_delivery_relid', referencedColumnName: 'rel_id', nullable: true)]
    private ?Partner $deliveryPartner = null;

    /** OSL-AB-GEB: Systempartner Abholung. */
    #[ORM\ManyToOne(targetEntity: Partner::class)]
    #[ORM\JoinColumn(name: 'pzo_pickup_relid', referencedColumnName: 'rel_id', nullable: true)]
    private ?Partner $pickupPartner = null;

    /**
     * OSL-PROD: ausgeschlossene Produkte.
     *
     * @var Collection<int, Product>
     */
    #[ORM\ManyToMany(targetEntity: Product::class)]
    #[ORM\JoinTable(name: 'spzo_postal_zone_product')]
    #[ORM\JoinColumn(name: 'pzp_pzoid', referencedColumnName: 'pzo_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'pzp_prdcode', referencedColumnName: 'prd_code', nullable: false)]
    private Collection $products;

    /** Straßenentfernung in km vom zustellenden Partner (Distance-API, PostalZoneDistance); NULL = noch nicht ermittelt. */
    #[ORM\Column(name: 'pzo_distance_km', nullable: true)]
    private ?int $distanceKm = null;

    /** Abgangsort der Entfernung: Land und PLZ des zustellenden Partners, z. B. "DE 34117". */
    #[ORM\Column(name: 'pzo_distance_from', length: 20, nullable: true)]
    private ?string $distanceFrom = null;

    /** Aus welcher Zonen-Version übernommen: gültig bis (NULL = aktueller Bestand). */
    #[ORM\Column(name: 'pzo_source_valid_to', type: 'date_immutable', nullable: true)]
    private ?\DateTimeImmutable $sourceValidTo = null;

    #[ORM\Column(name: 'pzo_taken_at', type: 'datetime_immutable')]
    private \DateTimeImmutable $takenAt;

    /** Zuletzt von Hand geändert (NULL = seit der Übernahme unverändert). */
    #[ORM\Column(name: 'pzo_edited_at', type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $editedAt = null;

    public function __construct(Country $country, string $plz, string $ort)
    {
        $this->country = $country;
        $this->plz = $plz;
        $this->ort = $ort;
        $this->takenAt = new \DateTimeImmutable();
        $this->products = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCountry(): Country
    {
        return $this->country;
    }

    public function getPlz(): string
    {
        return $this->plz;
    }

    public function getOrt(): string
    {
        return $this->ort;
    }

    public function getLabel(): string
    {
        return sprintf('%s %s %s', $this->country->getCode(), $this->plz, $this->ort);
    }

    public function getDeliveryHours(): ?int
    {
        return $this->deliveryHours;
    }

    public function setDeliveryHours(?int $deliveryHours): void
    {
        $this->deliveryHours = $deliveryHours;
    }

    public function getPickupHours(): ?int
    {
        return $this->pickupHours;
    }

    public function setPickupHours(?int $pickupHours): void
    {
        $this->pickupHours = $pickupHours;
    }

    public function getDeliveryPartner(): ?Partner
    {
        return $this->deliveryPartner;
    }

    public function setDeliveryPartner(?Partner $deliveryPartner): void
    {
        $this->deliveryPartner = $deliveryPartner;
    }

    public function getPickupPartner(): ?Partner
    {
        return $this->pickupPartner;
    }

    public function setPickupPartner(?Partner $pickupPartner): void
    {
        $this->pickupPartner = $pickupPartner;
    }

    /**
     * @return Collection<int, Product>
     */
    public function getProducts(): Collection
    {
        return $this->products;
    }

    /**
     * Produktcodes in gepflegter Reihenfolge, z. B. ['OEC08', 'OEC12'].
     *
     * @return list<string>
     */
    public function getProductCodes(): array
    {
        $products = $this->products->toArray();
        usort($products, static fn (Product $a, Product $b): int => [$a->getSortOrder(), $a->getCode()] <=> [$b->getSortOrder(), $b->getCode()]);

        return array_map(static fn (Product $product): string => $product->getCode(), $products);
    }

    /**
     * Produktausschluss, der beim Partner des Verteilergebiets Zustellung hinterlegt ist (nur Anzeige;
     * gepflegt wird er unter Partner und gilt für alle PLZ dieses Partners).
     *
     * @return list<string>
     */
    public function getPartnerExcludedCodes(): array
    {
        if (null === $this->deliveryPartner) {
            return [];
        }
        $products = $this->deliveryPartner->getExcludedProducts()->toArray();
        usort($products, static fn (Product $a, Product $b): int => [$a->getSortOrder(), $a->getCode()] <=> [$b->getSortOrder(), $b->getCode()]);

        return array_map(static fn (Product $product): string => $product->getCode(), $products);
    }

    /**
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
    }

    public function getSourceValidTo(): ?\DateTimeImmutable
    {
        return $this->sourceValidTo;
    }

    public function getTakenAt(): \DateTimeImmutable
    {
        return $this->takenAt;
    }

    public function getDistanceKm(): ?int
    {
        return $this->distanceKm;
    }

    /** Zone 1–5 aus der Entfernung (PostalZoneDistance::zoneFor); null = Entfernung unbekannt. */
    public function getDistanceZone(): ?int
    {
        return \App\Module\PostalZone\Service\PostalZoneDistance::zoneFor($this->distanceKm);
    }

    public function getDistanceFrom(): ?string
    {
        return $this->distanceFrom;
    }

    public function getEditedAt(): ?\DateTimeImmutable
    {
        return $this->editedAt;
    }

    public function markEdited(): void
    {
        $this->editedAt = new \DateTimeImmutable();
    }
}

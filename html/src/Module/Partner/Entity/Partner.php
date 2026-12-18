<?php

namespace App\Module\Partner\Entity;

use App\Module\Address\Entity\Address;
use App\Module\Country\Entity\Country;
use App\Module\Hub\Entity\Hub;
use App\Module\Product\Entity\Product;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Partner (Stammdaten) mit Rechnungsadresse und optional abweichender Lieferadresse.
 */
#[ORM\Entity]
#[ORM\Table(name: 'srel_partner')]
#[ORM\UniqueConstraint(name: 'uniq_srel_partner_relid', fields: ['relId'])]
#[UniqueEntity(fields: ['relId'], message: 'Diese Relid ist bereits vergeben.')]
#[ORM\UniqueConstraint(name: 'uniq_srel_partner_bez', fields: ['shortName'])]
#[UniqueEntity(fields: ['shortName'], message: 'Dieses Kürzel ist bereits vergeben.', ignoreNull: true)]
class Partner
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'rel_id')]
    private ?int $id = null;

    /** Fachliche Partnernummer, eindeutig. */
    #[ORM\Column(name: 'rel_relid')]
    #[Assert\NotNull(message: 'Bitte eine Relid angeben.')]
    #[Assert\Positive(message: 'Die Relid muss eine positive Zahl sein.')]
    private ?int $relId = null;

    /** Kurzbezeichnung, z. B. Systempartner-Kürzel. */
    #[ORM\Column(name: 'rel_bez', length: 5, nullable: true)]
    #[Assert\Length(max: 5, maxMessage: 'Das Kürzel darf höchstens {{ limit }} Zeichen lang sein.')]
    private ?string $shortName = null;

    #[ORM\Column(name: 'rel_name', length: 255)]
    #[Assert\NotBlank(message: 'Bitte einen Namen angeben.')]
    #[Assert\Length(max: 255, maxMessage: 'Der Name darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $name = '';

    /** Umsatzsteuer-Identifikationsnummer, z. B. DE123456789. */
    #[ORM\Column(name: 'rel_ustid', length: 20, nullable: true)]
    #[Assert\Length(max: 20, maxMessage: 'Die USt-ID darf höchstens {{ limit }} Zeichen lang sein.')]
    #[Assert\Regex(pattern: '/^[A-Z]{2}[A-Z0-9+*.]{2,18}$/', message: 'Die USt-ID muss mit dem Ländercode beginnen, z. B. DE123456789.')]
    private ?string $vatId = null;

    #[ORM\Column(name: 'rel_fon', length: 30, nullable: true)]
    #[Assert\Length(max: 30, maxMessage: 'Die Telefonnummer darf höchstens {{ limit }} Zeichen lang sein.')]
    private ?string $phone = null;

    #[ORM\Column(name: 'rel_active', options: ['default' => true])]
    private bool $active = true;

    /** Standort für die Karte: Breitengrad (WGS84), optional; nur zusammen mit dem Längengrad. */
    #[ORM\Column(name: 'rel_lat', type: 'decimal', precision: 9, scale: 6, nullable: true)]
    #[Assert\Range(min: -90, max: 90, notInRangeMessage: 'Der Breitengrad muss zwischen {{ min }} und {{ max }} liegen.')]
    private ?string $latitude = null;

    /** Standort für die Karte: Längengrad (WGS84), optional. */
    #[ORM\Column(name: 'rel_lng', type: 'decimal', precision: 9, scale: 6, nullable: true)]
    #[Assert\Range(min: -180, max: 180, notInRangeMessage: 'Der Längengrad muss zwischen {{ min }} und {{ max }} liegen.')]
    private ?string $longitude = null;

    #[ORM\OneToOne(targetEntity: Address::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\JoinColumn(name: 'rel_billing_adrid', referencedColumnName: 'adr_adrid', nullable: false)]
    #[Assert\NotNull(message: 'Bitte eine Rechnungsadresse angeben.')]
    #[Assert\Valid]
    private ?Address $billingAddress = null;

    #[ORM\OneToOne(targetEntity: Address::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\JoinColumn(name: 'rel_delivery_adrid', referencedColumnName: 'adr_adrid', nullable: true)]
    #[Assert\Valid]
    private ?Address $deliveryAddress = null;

    /**
     * Hubs, an denen der Partner teilnimmt (Zuordnungstabelle srel_partner_hub).
     *
     * @var Collection<int, Hub>
     */
    #[ORM\ManyToMany(targetEntity: Hub::class)]
    #[ORM\JoinTable(name: 'srel_partner_hub')]
    #[ORM\JoinColumn(name: 'rph_relid', referencedColumnName: 'rel_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'rph_hubcode', referencedColumnName: 'hub_code', nullable: false, onDelete: 'CASCADE')]
    #[ORM\OrderBy(['sortOrder' => 'ASC', 'code' => 'ASC'])]
    private Collection $hubs;

    /**
     * Produkte, die der Partner nicht führt (Produktausschluss, Zuordnungstabelle srel_partner_product).
     *
     * @var Collection<int, Product>
     */
    #[ORM\ManyToMany(targetEntity: Product::class)]
    #[ORM\JoinTable(name: 'srel_partner_product')]
    #[ORM\JoinColumn(name: 'rpp_relid', referencedColumnName: 'rel_id', nullable: false, onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(name: 'rpp_prdcode', referencedColumnName: 'prd_code', nullable: false, onDelete: 'CASCADE')]
    #[ORM\OrderBy(['sortOrder' => 'ASC', 'code' => 'ASC'])]
    private Collection $excludedProducts;

    public function __construct()
    {
        $this->hubs = new ArrayCollection();
        $this->excludedProducts = new ArrayCollection();
    }

    /**
     * @return Collection<int, Product>
     */
    public function getExcludedProducts(): Collection
    {
        return $this->excludedProducts;
    }

    public function addExcludedProduct(Product $product): self
    {
        if (!$this->excludedProducts->contains($product)) {
            $this->excludedProducts->add($product);
        }

        return $this;
    }

    public function removeExcludedProduct(Product $product): self
    {
        $this->excludedProducts->removeElement($product);

        return $this;
    }

    /**
     * @return Collection<int, Hub>
     */
    public function getHubs(): Collection
    {
        return $this->hubs;
    }

    public function hasHub(Hub $hub): bool
    {
        return $this->hubs->contains($hub);
    }

    public function addHub(Hub $hub): self
    {
        if (!$this->hubs->contains($hub)) {
            $this->hubs->add($hub);
        }

        return $this;
    }

    public function removeHub(Hub $hub): self
    {
        $this->hubs->removeElement($hub);

        return $this;
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getRelId(): ?int
    {
        return $this->relId;
    }

    public function setRelId(?int $relId): self
    {
        $this->relId = $relId;

        return $this;
    }

    public function getShortName(): ?string
    {
        return $this->shortName;
    }

    public function setShortName(?string $shortName): self
    {
        $shortName = null === $shortName ? '' : trim($shortName);
        $this->shortName = '' === $shortName ? null : strtoupper($shortName);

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

    public function getVatId(): ?string
    {
        return $this->vatId;
    }

    public function setVatId(?string $vatId): self
    {
        // Leerzeichen und Punkte aus der Eingabe entfernen, groß schreiben.
        $vatId = strtoupper(preg_replace('/[\s.\-]+/', '', (string) $vatId));
        $this->vatId = '' === $vatId ? null : $vatId;

        return $this;
    }

    public function getPhone(): ?string
    {
        return $this->phone;
    }

    public function setPhone(?string $phone): self
    {
        $phone = trim((string) $phone);
        $this->phone = '' === $phone ? null : $phone;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function setActive(bool $active): self
    {
        $this->active = $active;

        return $this;
    }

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

    public function getBillingAddress(): ?Address
    {
        return $this->billingAddress;
    }

    public function setBillingAddress(?Address $billingAddress): self
    {
        $this->billingAddress = $billingAddress;

        return $this;
    }

    public function getDeliveryAddress(): ?Address
    {
        return $this->deliveryAddress;
    }

    public function setDeliveryAddress(?Address $deliveryAddress): self
    {
        $this->deliveryAddress = $deliveryAddress;

        return $this;
    }

    public function hasDeliveryAddress(): bool
    {
        return null !== $this->deliveryAddress;
    }

    /**
     * Land des Partners = Land der Rechnungsadresse.
     */
    public function getCountry(): ?Country
    {
        return $this->billingAddress?->getCountry();
    }

    /**
     * Anzeige, z. B. "ABC – Muster GmbH".
     */
    public function getLabel(): string
    {
        return null !== $this->shortName ? sprintf('%s – %s', $this->shortName, $this->name) : $this->name;
    }
}

<?php

namespace App\Module\Address\Entity;

use App\Module\Country\Entity\Country;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Postanschrift, z. B. Rechnungs- oder Lieferadresse eines Partners.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sadr_address')]
#[ORM\Index(name: 'idx_sadr_address_country', columns: ['adr_cntcode'])]
class Address
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'adr_adrid')]
    private ?int $id = null;

    /** Optionaler Empfänger, z. B. Firma oder Abteilung. */
    #[ORM\Column(name: 'adr_name', length: 255, nullable: true)]
    #[Assert\Length(max: 255, maxMessage: 'Der Name darf höchstens {{ limit }} Zeichen lang sein.')]
    private ?string $name = null;

    #[ORM\Column(name: 'adr_street', length: 255)]
    #[Assert\NotBlank(message: 'Bitte eine Straße angeben.')]
    #[Assert\Length(max: 255, maxMessage: 'Die Straße darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $street = '';

    #[ORM\Column(name: 'adr_postcode', length: 20)]
    #[Assert\NotBlank(message: 'Bitte eine PLZ angeben.')]
    #[Assert\Length(max: 20, maxMessage: 'Die PLZ darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $postcode = '';

    #[ORM\Column(name: 'adr_location', length: 100)]
    #[Assert\NotBlank(message: 'Bitte einen Ort angeben.')]
    #[Assert\Length(max: 100, maxMessage: 'Der Ort darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $location = '';

    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'adr_cntcode', referencedColumnName: 'cnt_code', nullable: false)]
    #[Assert\NotNull(message: 'Bitte ein Land wählen.')]
    private ?Country $country = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): self
    {
        $name = null === $name ? '' : trim($name);
        $this->name = '' === $name ? null : $name;

        return $this;
    }

    public function getStreet(): string
    {
        return $this->street;
    }

    public function setStreet(?string $street): self
    {
        $this->street = trim((string) $street);

        return $this;
    }

    public function getPostcode(): string
    {
        return $this->postcode;
    }

    public function setPostcode(?string $postcode): self
    {
        $this->postcode = trim((string) $postcode);

        return $this;
    }

    public function getLocation(): string
    {
        return $this->location;
    }

    public function setLocation(?string $location): self
    {
        $this->location = trim((string) $location);

        return $this;
    }

    public function getCountry(): ?Country
    {
        return $this->country;
    }

    public function setCountry(?Country $country): self
    {
        $this->country = $country;

        return $this;
    }

    /**
     * Einzeilige Anzeige, z. B. "Hauptstr. 1, 1010 Wien, AT".
     */
    public function getOneLine(): string
    {
        return sprintf('%s, %s %s, %s', $this->street, $this->postcode, $this->location, $this->country?->getCode() ?? '');
    }
}

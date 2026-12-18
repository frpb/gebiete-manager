<?php

namespace App\Module\Surcharge\Entity;

use App\Module\Partner\Entity\Partner;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Aufschlag je Land und PLZ bzw. PLZ-Bereich (z. B. Ballungsraum, Gebietszuschlag), für ein ganzes Land
 * (PLZ leer, z. B. Maut) oder für einen Zustellpartner – dort optional beschränkt auf ein Land und einen PLZ-Bereich
 * (ohne Land: alle Gebiete des Partners).
 * Im Export gilt je Bezeichnung der genaueste Aufschlag (OslGebieteExport::resolveSurcharges):
 * Land → PLZ → Partner → Partner im Land → Partner im PLZ-Bereich.
 */
#[ORM\Entity]
#[ORM\Table(name: 'ssur_surcharge')]
#[ORM\Index(name: 'idx_ssur_surcharge_lookup', columns: ['sur_cntcode', 'sur_plz'])]
class Surcharge
{
    public const TYPE_PERCENT = 'Prozent';
    public const TYPE_AMOUNT = 'Betrag';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'sur_id')]
    private ?int $id = null;

    /** Land; leer nur bei einem Partner-Aufschlag für alle seine Gebiete. */
    #[ORM\Column(name: 'sur_cntcode', length: 2, nullable: true)]
    #[Assert\Regex(pattern: '/^[A-Z]{2}$/', message: 'Das Land ist ein Kürzel aus 2 Buchstaben, z. B. DE.')]
    private ?string $countryCode = null;

    /** Zustellpartner; gesetzt = Aufschlag gilt nur in Gebieten dieses Partners (ggf. nur im Land / PLZ-Bereich). */
    #[ORM\ManyToOne(targetEntity: Partner::class)]
    #[ORM\JoinColumn(name: 'sur_relid', referencedColumnName: 'rel_id', nullable: true)]
    private ?Partner $partner = null;

    /** PLZ von; leer = Aufschlag gilt für das ganze Land. */
    #[ORM\Column(name: 'sur_plz', length: 10, nullable: true)]
    #[Assert\Regex(pattern: '/^[0-9A-Z]{1,10}$/', message: 'Die PLZ darf nur Ziffern und Buchstaben enthalten (höchstens 10).')]
    private ?string $postalCode = null;

    /** PLZ bis; leer = nur die PLZ von. */
    #[ORM\Column(name: 'sur_plz_to', length: 10, nullable: true)]
    #[Assert\Regex(pattern: '/^[0-9A-Z]{1,10}$/', message: 'Die PLZ darf nur Ziffern und Buchstaben enthalten (höchstens 10).')]
    private ?string $postalCodeTo = null;

    #[ORM\Column(name: 'sur_type', length: 10)]
    #[Assert\Choice(choices: [self::TYPE_PERCENT, self::TYPE_AMOUNT], message: 'Bitte Prozent oder Betrag wählen.')]
    private string $type = self::TYPE_PERCENT;

    #[ORM\Column(name: 'sur_value', type: Types::DECIMAL, precision: 12, scale: 5)]
    #[Assert\NotBlank(message: 'Bitte einen Wert angeben.')]
    #[Assert\PositiveOrZero(message: 'Der Wert darf nicht negativ sein.')]
    private ?string $value = null;

    /** z. B. Ballungsraum, Gebietszuschlag, Maut. */
    #[ORM\Column(name: 'sur_label', length: 50)]
    #[Assert\NotBlank(message: 'Bitte eine Bezeichnung angeben.')]
    #[Assert\Length(max: 50, maxMessage: 'Die Bezeichnung darf höchstens {{ limit }} Zeichen lang sein.')]
    private string $label = '';

    /**
     * Version wie bei den Zonen: leer = aktueller, bearbeitbarer Stand; ein Datum = gesicherte Version
     * (wird beim Anlegen einer Zonen-Version geschrieben, in der Oberfläche nicht angezeigt).
     */
    #[ORM\Column(name: 'sur_valid_to', type: Types::DATE_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $validTo = null;

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCountryCode(): ?string
    {
        return $this->countryCode;
    }

    public function setCountryCode(?string $countryCode): self
    {
        $countryCode = strtoupper(trim((string) $countryCode));
        $this->countryCode = '' === $countryCode ? null : $countryCode;

        return $this;
    }

    public function getPartner(): ?Partner
    {
        return $this->partner;
    }

    public function setPartner(?Partner $partner): self
    {
        $this->partner = $partner;

        return $this;
    }

    public function getPostalCode(): ?string
    {
        return $this->postalCode;
    }

    public function setPostalCode(?string $postalCode): self
    {
        $postalCode = strtoupper(trim((string) $postalCode));
        $this->postalCode = '' === $postalCode ? null : $postalCode;

        return $this;
    }

    public function getPostalCodeTo(): ?string
    {
        return $this->postalCodeTo;
    }

    public function setPostalCodeTo(?string $postalCodeTo): self
    {
        $postalCodeTo = strtoupper(trim((string) $postalCodeTo));
        $this->postalCodeTo = '' === $postalCodeTo ? null : $postalCodeTo;

        return $this;
    }

    /** Bereich als Text: "1000–2399", "51149" oder null (ganzes Land). */
    public function getPostalRange(): ?string
    {
        if (null === $this->postalCode) {
            return null;
        }

        return null !== $this->postalCodeTo && $this->postalCodeTo !== $this->postalCode
            ? $this->postalCode.'–'.$this->postalCodeTo
            : $this->postalCode;
    }

    #[Assert\Callback]
    public function validateRange(ExecutionContextInterface $context): void
    {
        // Land oder Partner (oder beides); PLZ nur zusammen mit einem Land.
        if (null === $this->countryCode) {
            if (null === $this->partner) {
                $context->buildViolation('Bitte ein Land oder einen Partner angeben.')->atPath('countryCode')->addViolation();
            } elseif (null !== $this->postalCode || null !== $this->postalCodeTo) {
                $context->buildViolation('Für einen PLZ-Bereich bitte auch das Land angeben.')->atPath('countryCode')->addViolation();
            }

            return;
        }
        if (null === $this->postalCodeTo) {
            return;
        }
        if (null === $this->postalCode) {
            $context->buildViolation('Bitte auch „PLZ von“ angeben.')->atPath('postalCode')->addViolation();

            return;
        }
        if (str_pad($this->postalCodeTo, 10, '0', STR_PAD_LEFT) < str_pad($this->postalCode, 10, '0', STR_PAD_LEFT)) {
            $context->buildViolation('„PLZ bis“ liegt vor „PLZ von“.')->atPath('postalCodeTo')->addViolation();
        }
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function setType(?string $type): self
    {
        $this->type = (string) $type;

        return $this;
    }

    public function isPercent(): bool
    {
        return self::TYPE_PERCENT === $this->type;
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): self
    {
        $this->value = $value;

        return $this;
    }

    public function getLabel(): string
    {
        return $this->label;
    }

    public function setLabel(?string $label): self
    {
        $this->label = trim((string) $label);

        return $this;
    }

    public function getValidTo(): ?\DateTimeImmutable
    {
        return $this->validTo;
    }

    public function setValidTo(?\DateTimeImmutable $validTo): self
    {
        $this->validTo = $validTo;

        return $this;
    }

    /** Kurzbezeichnung für Meldungen, z. B. "DE 51149 Ballungsraum", "DK Maut" oder "Partner ABC Dienstleister". */
    public function getDisplayName(): string
    {
        if (null !== $this->partner) {
            $area = trim(preg_replace('/\s+/', ' ', sprintf('%s %s', $this->countryCode ?? '', $this->getPostalRange() ?? '')));

            return trim('Partner '.($this->partner->getShortName() ?? $this->partner->getName()).('' !== $area ? ' '.$area : '').' '.$this->label);
        }

        return trim(preg_replace('/\s+/', ' ', sprintf('%s %s %s', $this->countryCode, $this->getPostalRange() ?? '', $this->label)));
    }

    public function copy(): self
    {
        $copy = clone $this;
        $copy->id = null;

        return $copy;
    }
}

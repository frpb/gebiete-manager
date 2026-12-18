<?php

namespace App\Module\PostalCode\Entity;

use App\Module\Country\Entity\Country;
use Doctrine\ORM\Mapping as ORM;

/**
 * Postleitzahl mit Ort je Land, für Deutschland aus der Datafactory der Deutschen Post (DFBASIC_<Jahr>_m<Monat>.txt).
 * Eine Zeile je Kombination PLZ / Ortsschlüssel (ALORT) / Ortsteil; alle Felder 1:1 aus der Datei.
 * Befüllt wird die Tabelle ausschließlich über den Import (bin/console app:postal-code:import), der den
 * Bestand des importierten Landes komplett ersetzt; andere Länder bleiben unberührt.
 */
#[ORM\Entity(readOnly: true)]
#[ORM\Table(name: 'spst_postal_code')]
#[ORM\Index(name: 'idx_spst_postal_code_plz', columns: ['pst_cntcode', 'pst_plz'])]
#[ORM\Index(name: 'idx_spst_postal_code_oname', columns: ['pst_oname'])]
class PostalCode
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'pst_id')]
    private ?int $id = null;

    /** Land der PLZ (Verweis auf die Länderliste). */
    #[ORM\ManyToOne(targetEntity: Country::class)]
    #[ORM\JoinColumn(name: 'pst_cntcode', referencedColumnName: 'cnt_code', nullable: false)]
    private Country $country;

    /** PLZ (Deutschland 5-stellig; andere Länder bis 10 Zeichen, z. B. NL "1011 AB"). */
    #[ORM\Column(name: 'pst_plz', length: 10)]
    private string $plz = '';

    /** Alphanumerischer Ortsschlüssel der Post (ALORT). */
    #[ORM\Column(name: 'pst_alort', length: 8)]
    private string $alort = '';

    /** Ortsname (ONAME). */
    #[ORM\Column(name: 'pst_oname', length: 60)]
    private string $oname = '';

    /** Ortszusatz (OZUSATZ), z. B. "a. d. Ilm". */
    #[ORM\Column(name: 'pst_ozusatz', length: 60, nullable: true)]
    private ?string $ozusatz = null;

    /** Ortsteil (OTL_NAME). */
    #[ORM\Column(name: 'pst_otl_name', length: 80, nullable: true)]
    private ?string $ortsteil = null;

    #[ORM\Column(name: 'pst_bundesland', length: 40, nullable: true)]
    private ?string $bundesland = null;

    #[ORM\Column(name: 'pst_regierungsbezirk', length: 80, nullable: true)]
    private ?string $regierungsbezirk = null;

    #[ORM\Column(name: 'pst_kreis', length: 80, nullable: true)]
    private ?string $kreis = null;

    #[ORM\Column(name: 'pst_gemeinde', length: 80, nullable: true)]
    private ?string $gemeinde = null;

    /** Art der PLZ (PLZ_ART_AUSLIEFERUNG), z. B. Zustellung, Postfach, Einzel-Großempfänger. */
    #[ORM\Column(name: 'pst_plz_art', length: 40)]
    private string $plzArt = '';

    /** Amtlicher Gemeindeschlüssel zur PLZ (PLZ_KGS). */
    #[ORM\Column(name: 'pst_plz_kgs', length: 8, nullable: true)]
    private ?string $kgs = null;

    /** Herkunft, z. B. DFBASIC_2026_m10. */
    #[ORM\Column(name: 'pst_source', length: 40)]
    private string $source = '';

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

    public function getAlort(): string
    {
        return $this->alort;
    }

    public function getOname(): string
    {
        return $this->oname;
    }

    public function getOzusatz(): ?string
    {
        return $this->ozusatz;
    }

    public function getOrtsteil(): ?string
    {
        return $this->ortsteil;
    }

    public function getBundesland(): ?string
    {
        return $this->bundesland;
    }

    public function getRegierungsbezirk(): ?string
    {
        return $this->regierungsbezirk;
    }

    public function getKreis(): ?string
    {
        return $this->kreis;
    }

    public function getGemeinde(): ?string
    {
        return $this->gemeinde;
    }

    public function getPlzArt(): string
    {
        return $this->plzArt;
    }

    public function getKgs(): ?string
    {
        return $this->kgs;
    }

    public function getSource(): string
    {
        return $this->source;
    }
}

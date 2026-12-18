<?php

namespace App\Module\PostalArea\Entity;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * Geodaten je Postleitzahl (PLZ-Fläche): Mittelpunkt und vereinfachte Fläche als GeoJSON-Geometrie.
 * Wird über den Import (Dashboard oder app:postal-area:import) je Land komplett ersetzt, z. B. aus
 * OpenStreetMap-Daten oder später aus Daten der Deutschen Post; die Quelle steht in gpa_source.
 */
#[ORM\Entity]
#[ORM\Table(name: 'sgeo_postal_area')]
#[ORM\UniqueConstraint(name: 'uniq_sgeo_postal_area_plz', columns: ['gpa_cntcode', 'gpa_plz'])]
class PostalArea
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(name: 'gpa_id')]
    private ?int $id = null;

    #[ORM\Column(name: 'gpa_cntcode', length: 2)]
    private string $countryCode = 'DE';

    #[ORM\Column(name: 'gpa_plz', length: 10)]
    private string $postalCode = '';

    /** Mittelpunkt (Schwerpunkt der größten Teilfläche), WGS84. */
    #[ORM\Column(name: 'gpa_lat', type: Types::DECIMAL, precision: 9, scale: 6)]
    private string $latitude = '0';

    #[ORM\Column(name: 'gpa_lng', type: Types::DECIMAL, precision: 9, scale: 6)]
    private string $longitude = '0';

    /** Vereinfachte Fläche als GeoJSON-Geometrie (Polygon oder MultiPolygon), Koordinaten [Länge, Breite]. */
    #[ORM\Column(name: 'gpa_geometry', type: Types::TEXT, length: 16777215)]
    private string $geometry = '';

    /** Herkunft, z. B. Dateiname bzw. Stand der Daten. */
    #[ORM\Column(name: 'gpa_source', length: 100)]
    private string $source = '';

    #[ORM\Column(name: 'gpa_imported_at', type: Types::DATETIME_IMMUTABLE)]
    private \DateTimeImmutable $importedAt;

    public function __construct()
    {
        $this->importedAt = new \DateTimeImmutable();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    public function getPostalCode(): string
    {
        return $this->postalCode;
    }

    public function getLatitude(): string
    {
        return $this->latitude;
    }

    public function getLongitude(): string
    {
        return $this->longitude;
    }

    public function getGeometry(): string
    {
        return $this->geometry;
    }

    public function getSource(): string
    {
        return $this->source;
    }

    public function getImportedAt(): \DateTimeImmutable
    {
        return $this->importedAt;
    }
}

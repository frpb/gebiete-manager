<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Länder: internationales Kfz-Länderkennzeichen (cnt_plate_code, z. B. D, A, CH); vorhandene Länder werden mit dem
 * üblichen Kennzeichen befüllt (gleiche Liste wie App\Module\Country\VehicleCountryCode, hier fest hinterlegt, damit
 * die Migration unabhängig vom Anwendungscode bleibt). Bereits gesetzte Kennzeichen bleiben unverändert.
 */
final class Version20261222100000 extends AbstractMigration
{
    private const CODES = [
        'AD' => 'AND', 'AL' => 'AL', 'AM' => 'AM', 'AT' => 'A', 'AZ' => 'AZ', 'BA' => 'BIH', 'BE' => 'B', 'BG' => 'BG',
        'BY' => 'BY', 'CA' => 'CDN', 'CH' => 'CH', 'CN' => 'RC', 'CY' => 'CY', 'CZ' => 'CZ', 'DE' => 'D', 'DK' => 'DK',
        'EE' => 'EST', 'ES' => 'E', 'FI' => 'FIN', 'FO' => 'FO', 'FR' => 'F', 'GB' => 'GB', 'GE' => 'GE', 'GI' => 'GBZ',
        'GR' => 'GR', 'HR' => 'HR', 'HU' => 'H', 'IE' => 'IRL', 'IL' => 'IL', 'IS' => 'IS', 'IT' => 'I', 'JP' => 'J',
        'KZ' => 'KZ', 'LI' => 'FL', 'LT' => 'LT', 'LU' => 'L', 'LV' => 'LV', 'MA' => 'MA', 'MC' => 'MC', 'MD' => 'MD',
        'ME' => 'MNE', 'MK' => 'NMK', 'MT' => 'M', 'NL' => 'NL', 'NO' => 'N', 'PL' => 'PL', 'PT' => 'P', 'RO' => 'RO',
        'RS' => 'SRB', 'RU' => 'RUS', 'SE' => 'S', 'SI' => 'SLO', 'SK' => 'SK', 'SM' => 'RSM', 'TN' => 'TN', 'TR' => 'TR',
        'UA' => 'UA', 'US' => 'USA', 'VA' => 'V', 'XK' => 'RKS',
    ];

    public function getDescription(): string
    {
        return 'Länder: Kfz-Länderkennzeichen (cnt_plate_code), vorhandene Länder befüllt';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('scnt_country')->hasColumn('cnt_plate_code')) {
            $this->addSql('ALTER TABLE scnt_country ADD cnt_plate_code VARCHAR(3) DEFAULT NULL');
        }
        foreach (self::CODES as $iso => $plate) {
            $this->addSql('UPDATE scnt_country SET cnt_plate_code = ? WHERE cnt_code = ? AND cnt_plate_code IS NULL', [$plate, $iso]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE scnt_country DROP cnt_plate_code');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Vollständige Versionierung:
 *   - sdis_distance_version: Entfernungen beim Anlegen einer Version mitgesichert, damit die DE-Zonen einer Version im
 *     Export unverändert bleiben, auch wenn der Zwischenspeicher sdis_distance später geleert oder neu gefüllt wird.
 *   - spst_postal_code_version: die Zustell-PLZ (Ort, Art, Gemeinde …, ohne Ortsteile) zum Zeitpunkt der Version, damit
 *     nachvollziehbar bleibt, welche PLZ damals galten, auch nach einem neuen Import der Postleitzahlen.
 */
final class Version20261223100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Entfernungen und Zustell-PLZ je Version (sdis_distance_version, spst_postal_code_version)';
    }

    public function up(Schema $schema): void
    {
        // IF NOT EXISTS: per schema_filter aus dem Schema-Abgleich ausgenommen (keine Entity).
        $this->addSql('CREATE TABLE IF NOT EXISTS sdis_distance_version (
            dve_valid_to DATE NOT NULL,
            dve_from_cntcode VARCHAR(5) NOT NULL,
            dve_from_plz VARCHAR(10) NOT NULL,
            dve_to_cntcode VARCHAR(5) NOT NULL,
            dve_to_plz VARCHAR(10) NOT NULL,
            dve_km INT NOT NULL,
            PRIMARY KEY (dve_valid_to, dve_from_cntcode, dve_from_plz, dve_to_cntcode, dve_to_plz)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE IF NOT EXISTS spst_postal_code_version (
            pcv_id INT AUTO_INCREMENT NOT NULL,
            pcv_valid_to DATE NOT NULL,
            pcv_cntcode VARCHAR(5) NOT NULL,
            pcv_plz VARCHAR(10) NOT NULL,
            pcv_oname VARCHAR(60) NOT NULL,
            pcv_ozusatz VARCHAR(60) DEFAULT NULL,
            pcv_plz_art VARCHAR(40) NOT NULL,
            pcv_gemeinde VARCHAR(80) DEFAULT NULL,
            pcv_kreis VARCHAR(80) DEFAULT NULL,
            pcv_regierungsbezirk VARCHAR(80) DEFAULT NULL,
            pcv_bundesland VARCHAR(40) DEFAULT NULL,
            pcv_source VARCHAR(40) NOT NULL,
            PRIMARY KEY (pcv_id),
            INDEX idx_spst_postal_code_version_plz (pcv_valid_to, pcv_cntcode, pcv_plz)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS spst_postal_code_version');
        $this->addSql('DROP TABLE IF EXISTS sdis_distance_version');
    }
}

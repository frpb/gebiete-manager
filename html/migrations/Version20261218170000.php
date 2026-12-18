<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Tabelle für die Geodaten je Postleitzahl (PLZ-Flächen für die Karte). Befüllt wird sie über den Import.
 */
final class Version20261218170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PLZ-Flächen (sgeo_postal_area)';
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('sgeo_postal_area')) {
            return;
        }
        $this->addSql('CREATE TABLE sgeo_postal_area (
            gpa_id INT AUTO_INCREMENT NOT NULL,
            gpa_cntcode VARCHAR(2) NOT NULL,
            gpa_plz VARCHAR(10) NOT NULL,
            gpa_lat NUMERIC(9, 6) NOT NULL,
            gpa_lng NUMERIC(9, 6) NOT NULL,
            gpa_geometry MEDIUMTEXT NOT NULL,
            gpa_source VARCHAR(100) NOT NULL,
            gpa_imported_at DATETIME NOT NULL,
            UNIQUE INDEX uniq_sgeo_postal_area_plz (gpa_cntcode, gpa_plz),
            PRIMARY KEY (gpa_id)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sgeo_postal_area');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Entfernungen über die Distance-API (OSL-Clearing):
 *   - sapp_setting: Einstellungen der Anwendung (z. B. Adresse und Token der Distance-API, Token verschlüsselt);
 *     nicht Teil der Datensicherung.
 *   - sdis_distance: Zwischenspeicher je Strecke (Land/PLZ Absender → Land/PLZ Empfänger), damit jede Strecke
 *     nur einmal abgefragt wird.
 *   - spzo_postal_zone: Entfernung je Zeile der PLZ-Zuordnung (vom zustellenden Partner) und dessen Abgangs-PLZ.
 */
final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Distance-API: Einstellungen, Entfernungs-Zwischenspeicher, Entfernung in der PLZ-Zuordnung';
    }

    public function up(Schema $schema): void
    {
        // IF NOT EXISTS: beide Tabellen sind per schema_filter aus dem Schema-Abgleich ausgenommen (keine Entity).
        $this->addSql('CREATE TABLE IF NOT EXISTS sapp_setting (
            set_key VARCHAR(64) NOT NULL,
            set_value TEXT DEFAULT NULL,
            set_updated_at DATETIME NOT NULL,
            PRIMARY KEY (set_key)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
        $this->addSql('CREATE TABLE IF NOT EXISTS sdis_distance (
            dis_from_cntcode VARCHAR(5) NOT NULL,
            dis_from_plz VARCHAR(10) NOT NULL,
            dis_to_cntcode VARCHAR(5) NOT NULL,
            dis_to_plz VARCHAR(10) NOT NULL,
            dis_km INT DEFAULT NULL,
            dis_error VARCHAR(255) DEFAULT NULL,
            dis_fetched_at DATETIME NOT NULL,
            PRIMARY KEY (dis_from_cntcode, dis_from_plz, dis_to_cntcode, dis_to_plz)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');

        $table = $schema->getTable('spzo_postal_zone');
        if (!$table->hasColumn('pzo_distance_km')) {
            $this->addSql('ALTER TABLE spzo_postal_zone ADD pzo_distance_km INT DEFAULT NULL, ADD pzo_distance_from VARCHAR(20) DEFAULT NULL');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE spzo_postal_zone DROP pzo_distance_km, DROP pzo_distance_from');
        $this->addSql('DROP TABLE IF EXISTS sdis_distance');
        $this->addSql('DROP TABLE IF EXISTS sapp_setting');
    }
}

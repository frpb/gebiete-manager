<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Hubs: Standort (Geokoordinaten, optional – auf der Karte als eigenes Symbol) und Versionierung wie die Partner:
 *   - shub_hub_version: je Version und Hub Kürzel, Name, Reihenfolge, Standort;
 *   - sprd_product_version bekommt die Reihenfolge (ppv_sort), damit eine Version die Produkte wie damals sortiert.
 * Bereits vorhandene Versionen bekommen einmalig den heutigen Stand (es gibt keinen älteren).
 */
final class Version20261220100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Hubs: Geokoordinaten (hub_lat, hub_lng), Hub-Versionen (shub_hub_version), Produkt-Reihenfolge je Version';
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('shub_hub')->hasColumn('hub_lat')) {
            $this->addSql('ALTER TABLE shub_hub ADD hub_lat NUMERIC(9, 6) DEFAULT NULL, ADD hub_lng NUMERIC(9, 6) DEFAULT NULL');
        }
        // IF NOT EXISTS / INSERT IGNORE: die Versionstabellen sind per schema_filter aus dem Schema-Abgleich ausgenommen.
        $this->addSql('CREATE TABLE IF NOT EXISTS shub_hub_version (
            hve_valid_to DATE NOT NULL,
            hve_code VARCHAR(5) NOT NULL,
            hve_name VARCHAR(100) NOT NULL,
            hve_sort INT NOT NULL DEFAULT 0,
            hve_lat NUMERIC(9, 6) DEFAULT NULL,
            hve_lng NUMERIC(9, 6) DEFAULT NULL,
            PRIMARY KEY (hve_valid_to, hve_code)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
        $this->addSql('INSERT IGNORE INTO shub_hub_version (hve_valid_to, hve_code, hve_name, hve_sort, hve_lat, hve_lng)
            SELECT v.valid_to, h.hub_code, h.hub_name, h.hub_sort, h.hub_lat, h.hub_lng
            FROM shub_hub h JOIN (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v');
        $this->addSql('ALTER TABLE sprd_product_version ADD COLUMN IF NOT EXISTS ppv_sort INT DEFAULT NULL');
        $this->addSql('UPDATE sprd_product_version v JOIN sprd_product p ON p.prd_code = v.ppv_prdcode SET v.ppv_sort = p.prd_sort WHERE v.ppv_sort IS NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS shub_hub_version');
        $this->addSql('ALTER TABLE sprd_product_version DROP COLUMN IF EXISTS ppv_sort');
        $this->addSql('ALTER TABLE shub_hub DROP hub_lat, DROP hub_lng');
    }
}

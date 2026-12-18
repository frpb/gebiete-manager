<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Partner- und Produkt-Stammdaten je Zonen-Version einfrieren:
 *   - srel_partner_version: je Version und Partner Relid, Kürzel, Name, USt-ID, Telefon, Aktiv, Standort,
 *     Rechnungs- und Lieferadresse, Hub-Teilnahme und Produktausschluss (Codes mit Komma);
 *   - sprd_product_version: je Version und Produkt Name und Aktiv.
 * Bereits vorhandene Versionen bekommen einmalig den heutigen Stand (es gibt keinen älteren).
 */
final class Version20261219090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Versionen: Partner- und Produkt-Stammdaten je gültig bis (srel_partner_version, sprd_product_version)';
    }

    public function up(Schema $schema): void
    {
        // IF NOT EXISTS / INSERT IGNORE statt $schema->hasTable(): beide Tabellen sind per schema_filter aus dem
        // Schema-Abgleich ausgenommen (doctrine.yaml) und für $schema unsichtbar. So bleibt die Migration wiederholbar.
        {
            $this->addSql('CREATE TABLE IF NOT EXISTS srel_partner_version (
                pve_id INT AUTO_INCREMENT NOT NULL,
                pve_valid_to DATE NOT NULL,
                pve_rel_id INT NOT NULL,
                pve_relid INT NOT NULL,
                pve_bez VARCHAR(5) DEFAULT NULL,
                pve_name VARCHAR(255) NOT NULL,
                pve_ustid VARCHAR(20) DEFAULT NULL,
                pve_fon VARCHAR(30) DEFAULT NULL,
                pve_active TINYINT(1) NOT NULL,
                pve_lat NUMERIC(9, 6) DEFAULT NULL,
                pve_lng NUMERIC(9, 6) DEFAULT NULL,
                pve_billing_name VARCHAR(255) DEFAULT NULL,
                pve_billing_street VARCHAR(255) DEFAULT NULL,
                pve_billing_postcode VARCHAR(20) DEFAULT NULL,
                pve_billing_location VARCHAR(100) DEFAULT NULL,
                pve_billing_cntcode VARCHAR(5) DEFAULT NULL,
                pve_delivery_name VARCHAR(255) DEFAULT NULL,
                pve_delivery_street VARCHAR(255) DEFAULT NULL,
                pve_delivery_postcode VARCHAR(20) DEFAULT NULL,
                pve_delivery_location VARCHAR(100) DEFAULT NULL,
                pve_delivery_cntcode VARCHAR(5) DEFAULT NULL,
                pve_hubs VARCHAR(255) DEFAULT NULL,
                pve_excluded_products VARCHAR(255) DEFAULT NULL,
                UNIQUE INDEX uniq_srel_partner_version (pve_valid_to, pve_rel_id),
                PRIMARY KEY (pve_id)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
            $this->addSql(self::partnerSnapshotSql('v.valid_to', 'JOIN (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v'));
        }
        {
            $this->addSql('CREATE TABLE IF NOT EXISTS sprd_product_version (
                ppv_valid_to DATE NOT NULL,
                ppv_prdcode VARCHAR(10) NOT NULL,
                ppv_name VARCHAR(100) DEFAULT NULL,
                ppv_active TINYINT(1) NOT NULL,
                PRIMARY KEY (ppv_valid_to, ppv_prdcode)
            ) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
            $this->addSql('INSERT IGNORE INTO sprd_product_version (ppv_valid_to, ppv_prdcode, ppv_name, ppv_active)
                SELECT v.valid_to, pr.prd_code, pr.prd_name, pr.prd_active
                FROM sprd_product pr JOIN (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS srel_partner_version');
        $this->addSql('DROP TABLE IF EXISTS sprd_product_version');
    }

    /** Wie ZoneVersionService::copyPartners(), hier für alle vorhandenen Versionen auf einmal. */
    private static function partnerSnapshotSql(string $validTo, string $join): string
    {
        return 'INSERT IGNORE INTO srel_partner_version (pve_valid_to, pve_rel_id, pve_relid, pve_bez, pve_name, pve_ustid, pve_fon, pve_active, pve_lat, pve_lng,
                pve_billing_name, pve_billing_street, pve_billing_postcode, pve_billing_location, pve_billing_cntcode,
                pve_delivery_name, pve_delivery_street, pve_delivery_postcode, pve_delivery_location, pve_delivery_cntcode,
                pve_hubs, pve_excluded_products)
            SELECT '.$validTo.', p.rel_id, p.rel_relid, p.rel_bez, p.rel_name, p.rel_ustid, p.rel_fon, p.rel_active, p.rel_lat, p.rel_lng,
                b.adr_name, b.adr_street, b.adr_postcode, b.adr_location, b.adr_cntcode,
                d.adr_name, d.adr_street, d.adr_postcode, d.adr_location, d.adr_cntcode,
                (SELECT GROUP_CONCAT(ph.rph_hubcode ORDER BY h.hub_sort, h.hub_code SEPARATOR \',\') FROM srel_partner_hub ph JOIN shub_hub h ON h.hub_code = ph.rph_hubcode WHERE ph.rph_relid = p.rel_id),
                (SELECT GROUP_CONCAT(pp.rpp_prdcode ORDER BY pr.prd_sort, pr.prd_code SEPARATOR \',\') FROM srel_partner_product pp JOIN sprd_product pr ON pr.prd_code = pp.rpp_prdcode WHERE pp.rpp_relid = p.rel_id)
            FROM srel_partner p
            LEFT JOIN sadr_address b ON b.adr_adrid = p.rel_billing_adrid
            LEFT JOIN sadr_address d ON d.adr_adrid = p.rel_delivery_adrid
            '.$join;
    }
}

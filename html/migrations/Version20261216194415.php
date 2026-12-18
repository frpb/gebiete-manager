<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Platforms\MariaDBPlatform;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Basis-Schema. Ersetzt die früheren Migrationen bis Version20261216310000 und legt nur die Struktur an, keine Daten.
 * Die Daten kommen über die Sicherung/Wiederherstellung (Modul Backup).
 *
 * Existieren die Tabellen schon (z. B. nach dem Einspielen einer älteren Sicherung), wird die Migration
 * übersprungen und nur als ausgeführt vermerkt.
 */
final class Version20261216194415 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Basis-Schema (nur Struktur, keine Daten)';
    }

    /** DDL in MariaDB beendet Transaktionen ohnehin implizit. */
    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->abortIf(!$this->connection->getDatabasePlatform() instanceof MariaDBPlatform, 'Diese Migration ist für MariaDB geschrieben.');
        $this->skipIf($schema->hasTable('ausr_user'), 'Tabellen existieren bereits, Basis-Schema wird nur als ausgeführt vermerkt.');

        // Tabellen
        $this->addSql('CREATE TABLE ausr_role (rol_rolid INT AUTO_INCREMENT NOT NULL, rol_name VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, UNIQUE INDEX uniq_ausr_role_name (rol_name), PRIMARY KEY (rol_rolid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE ausr_user (usr_usrid INT AUTO_INCREMENT NOT NULL, usr_email VARCHAR(180) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, usr_password VARCHAR(255) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, UNIQUE INDEX uniq_ausr_user_email (usr_email), PRIMARY KEY (usr_usrid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE ausr_user_role (usr_usrid INT NOT NULL, rol_rolid INT NOT NULL, INDEX IDX_11D66FF119E0D63B (usr_usrid), INDEX IDX_11D66FF1DF23C248 (rol_rolid), PRIMARY KEY (usr_usrid, rol_rolid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE messenger_messages (id BIGINT AUTO_INCREMENT NOT NULL, body LONGTEXT CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, headers LONGTEXT CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, queue_name VARCHAR(190) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, created_at DATETIME NOT NULL, available_at DATETIME NOT NULL, delivered_at DATETIME DEFAULT NULL, INDEX IDX_75EA56E0FB7336F0E3BD61CE16BA31DBBF396750 (queue_name, available_at, delivered_at, id), PRIMARY KEY (id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE sadr_address (adr_adrid INT AUTO_INCREMENT NOT NULL, adr_name VARCHAR(255) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, adr_street VARCHAR(255) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, adr_postcode VARCHAR(20) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, adr_location VARCHAR(100) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, adr_cntcode VARCHAR(2) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, INDEX idx_sadr_address_country (adr_cntcode), PRIMARY KEY (adr_adrid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE scnt_country (cnt_code VARCHAR(2) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, cnt_name VARCHAR(100) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, cnt_active TINYINT DEFAULT 1 NOT NULL, PRIMARY KEY (cnt_code)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE shub_hub (hub_code VARCHAR(5) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, hub_name VARCHAR(100) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, hub_sort INT DEFAULT 0 NOT NULL, PRIMARY KEY (hub_code)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE sprd_product (prd_code VARCHAR(10) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, prd_name VARCHAR(100) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, prd_sort INT DEFAULT 0 NOT NULL, prd_active TINYINT DEFAULT 1 NOT NULL, PRIMARY KEY (prd_code)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE spst_postal_code (pst_id INT AUTO_INCREMENT NOT NULL, pst_cntcode VARCHAR(2) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pst_plz VARCHAR(10) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pst_alort VARCHAR(8) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pst_oname VARCHAR(60) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pst_ozusatz VARCHAR(60) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_otl_name VARCHAR(80) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_bundesland VARCHAR(40) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_regierungsbezirk VARCHAR(80) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_kreis VARCHAR(80) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_gemeinde VARCHAR(80) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_plz_art VARCHAR(40) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pst_plz_kgs VARCHAR(8) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, pst_source VARCHAR(40) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, INDEX IDX_3FFA81797B313FEE (pst_cntcode), INDEX idx_spst_postal_code_oname (pst_oname), INDEX idx_spst_postal_code_plz (pst_cntcode, pst_plz), PRIMARY KEY (pst_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE spzo_postal_zone (pzo_id INT AUTO_INCREMENT NOT NULL, pzo_plz VARCHAR(10) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pzo_ort VARCHAR(60) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pzo_delivery_hours SMALLINT DEFAULT NULL, pzo_pickup_hours SMALLINT DEFAULT NULL, pzo_source_valid_to DATE DEFAULT NULL, pzo_taken_at DATETIME NOT NULL, pzo_edited_at DATETIME DEFAULT NULL, pzo_cntcode VARCHAR(2) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, pzo_delivery_relid INT DEFAULT NULL, pzo_pickup_relid INT DEFAULT NULL, INDEX IDX_159C97DF88CF09A6 (pzo_pickup_relid), INDEX IDX_159C97DFA2041C00 (pzo_delivery_relid), INDEX IDX_159C97DFA9B1C888 (pzo_cntcode), INDEX idx_spzo_postal_zone_ort (pzo_ort), UNIQUE INDEX uniq_spzo_postal_zone_place (pzo_cntcode, pzo_plz, pzo_ort), PRIMARY KEY (pzo_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE spzo_postal_zone_product (pzp_pzoid INT NOT NULL, pzp_prdcode VARCHAR(10) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, INDEX IDX_90F407187AB169AF (pzp_pzoid), INDEX IDX_90F40718980A9619 (pzp_prdcode), PRIMARY KEY (pzp_pzoid, pzp_prdcode)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE srel_partner (rel_id INT AUTO_INCREMENT NOT NULL, rel_relid INT NOT NULL, rel_bez VARCHAR(5) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, rel_name VARCHAR(255) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, rel_ustid VARCHAR(20) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, rel_fon VARCHAR(30) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, rel_active TINYINT DEFAULT 1 NOT NULL, rel_billing_adrid INT NOT NULL, rel_delivery_adrid INT DEFAULT NULL, UNIQUE INDEX UNIQ_2397C3DF39810F7E (rel_billing_adrid), UNIQUE INDEX UNIQ_2397C3DFD68F6D94 (rel_delivery_adrid), UNIQUE INDEX uniq_srel_partner_bez (rel_bez), UNIQUE INDEX uniq_srel_partner_relid (rel_relid), PRIMARY KEY (rel_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE srel_partner_hub (rph_relid INT NOT NULL, rph_hubcode VARCHAR(5) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, INDEX IDX_74A33BCE62848C9 (rph_hubcode), INDEX IDX_74A33BCEE14A25B8 (rph_relid), PRIMARY KEY (rph_relid, rph_hubcode)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE srel_partner_product (rpp_relid INT NOT NULL, rpp_prdcode VARCHAR(10) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, INDEX IDX_3C87759B57BF711 (rpp_relid), INDEX IDX_3C87759D744BF11 (rpp_prdcode), PRIMARY KEY (rpp_relid, rpp_prdcode)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE szon_zone (zon_zonid INT AUTO_INCREMENT NOT NULL, zon_valid_from DATE NOT NULL, zon_valid_to DATE DEFAULT NULL, zon_value VARCHAR(255) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, zon_zip_from VARCHAR(10) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, zon_zip_to VARCHAR(10) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, zon_ztyid VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zon_cntcode VARCHAR(2) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zon_relid INT DEFAULT NULL, INDEX IDX_665B73C19CD9911D (zon_relid), INDEX idx_szon_zone_country (zon_cntcode), INDEX idx_szon_zone_lookup (zon_ztyid, zon_cntcode, zon_valid_from), INDEX IDX_665B73C15EE18BBD (zon_ztyid), PRIMARY KEY (zon_zonid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE szon_zone_product (zzp_zonid INT NOT NULL, zzp_prdcode VARCHAR(10) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, INDEX IDX_BCB512167AA5CE9D (zzp_prdcode), INDEX IDX_BCB51216C32A360A (zzp_zonid), PRIMARY KEY (zzp_zonid, zzp_prdcode)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');
        $this->addSql('CREATE TABLE szon_zone_type (zty_ztyid VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zty_code VARCHAR(32) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zty_label VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zty_description VARCHAR(255) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, zty_notice VARCHAR(500) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, zty_value_label VARCHAR(64) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zty_value_placeholder VARCHAR(64) CHARACTER SET utf8mb4 DEFAULT NULL COLLATE `utf8mb4_general_ci`, zty_value_format VARCHAR(16) CHARACTER SET utf8mb4 NOT NULL COLLATE `utf8mb4_general_ci`, zty_sort INT NOT NULL, UNIQUE INDEX uniq_szon_zone_type_code (zty_code), PRIMARY KEY (zty_ztyid)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB COMMENT = \'\' ');

        // Fremdschlüssel (erst, wenn alle Tabellen existieren)
        $this->addSql('ALTER TABLE ausr_user_role ADD CONSTRAINT `FK_11D66FF119E0D63B` FOREIGN KEY (usr_usrid) REFERENCES ausr_user (usr_usrid) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE ausr_user_role ADD CONSTRAINT `FK_11D66FF1DF23C248` FOREIGN KEY (rol_rolid) REFERENCES ausr_role (rol_rolid) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE sadr_address ADD CONSTRAINT `fk_sadr_address_country` FOREIGN KEY (adr_cntcode) REFERENCES scnt_country (cnt_code)');
        $this->addSql('ALTER TABLE spst_postal_code ADD CONSTRAINT `FK_3FFA81797B313FEE` FOREIGN KEY (pst_cntcode) REFERENCES scnt_country (cnt_code)');
        $this->addSql('ALTER TABLE spzo_postal_zone ADD CONSTRAINT `FK_159C97DF88CF09A6` FOREIGN KEY (pzo_pickup_relid) REFERENCES srel_partner (rel_id)');
        $this->addSql('ALTER TABLE spzo_postal_zone ADD CONSTRAINT `FK_159C97DFA2041C00` FOREIGN KEY (pzo_delivery_relid) REFERENCES srel_partner (rel_id)');
        $this->addSql('ALTER TABLE spzo_postal_zone ADD CONSTRAINT `FK_159C97DFA9B1C888` FOREIGN KEY (pzo_cntcode) REFERENCES scnt_country (cnt_code)');
        $this->addSql('ALTER TABLE spzo_postal_zone_product ADD CONSTRAINT `FK_90F407187AB169AF` FOREIGN KEY (pzp_pzoid) REFERENCES spzo_postal_zone (pzo_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE spzo_postal_zone_product ADD CONSTRAINT `FK_90F40718980A9619` FOREIGN KEY (pzp_prdcode) REFERENCES sprd_product (prd_code)');
        $this->addSql('ALTER TABLE srel_partner ADD CONSTRAINT `fk_srel_partner_billing_address` FOREIGN KEY (rel_billing_adrid) REFERENCES sadr_address (adr_adrid)');
        $this->addSql('ALTER TABLE srel_partner ADD CONSTRAINT `fk_srel_partner_delivery_address` FOREIGN KEY (rel_delivery_adrid) REFERENCES sadr_address (adr_adrid)');
        $this->addSql('ALTER TABLE srel_partner_hub ADD CONSTRAINT `FK_74A33BCE62848C9` FOREIGN KEY (rph_hubcode) REFERENCES shub_hub (hub_code) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE srel_partner_hub ADD CONSTRAINT `FK_74A33BCEE14A25B8` FOREIGN KEY (rph_relid) REFERENCES srel_partner (rel_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE srel_partner_product ADD CONSTRAINT `FK_3C87759B57BF711` FOREIGN KEY (rpp_relid) REFERENCES srel_partner (rel_id) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE srel_partner_product ADD CONSTRAINT `FK_3C87759D744BF11` FOREIGN KEY (rpp_prdcode) REFERENCES sprd_product (prd_code) ON DELETE CASCADE');
        $this->addSql('ALTER TABLE szon_zone ADD CONSTRAINT `FK_665B73C19CD9911D` FOREIGN KEY (zon_relid) REFERENCES srel_partner (rel_id)');
        $this->addSql('ALTER TABLE szon_zone ADD CONSTRAINT `fk_szon_zone_country` FOREIGN KEY (zon_cntcode) REFERENCES scnt_country (cnt_code)');
        $this->addSql('ALTER TABLE szon_zone ADD CONSTRAINT `fk_szon_zone_zone_type` FOREIGN KEY (zon_ztyid) REFERENCES szon_zone_type (zty_ztyid)');
        $this->addSql('ALTER TABLE szon_zone_product ADD CONSTRAINT `FK_BCB512167AA5CE9D` FOREIGN KEY (zzp_prdcode) REFERENCES sprd_product (prd_code)');
        $this->addSql('ALTER TABLE szon_zone_product ADD CONSTRAINT `FK_BCB51216C32A360A` FOREIGN KEY (zzp_zonid) REFERENCES szon_zone (zon_zonid) ON DELETE CASCADE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('SET FOREIGN_KEY_CHECKS=0');
        $this->addSql('DROP TABLE ausr_role');
        $this->addSql('DROP TABLE ausr_user');
        $this->addSql('DROP TABLE ausr_user_role');
        $this->addSql('DROP TABLE messenger_messages');
        $this->addSql('DROP TABLE sadr_address');
        $this->addSql('DROP TABLE scnt_country');
        $this->addSql('DROP TABLE shub_hub');
        $this->addSql('DROP TABLE sprd_product');
        $this->addSql('DROP TABLE spst_postal_code');
        $this->addSql('DROP TABLE spzo_postal_zone');
        $this->addSql('DROP TABLE spzo_postal_zone_product');
        $this->addSql('DROP TABLE srel_partner');
        $this->addSql('DROP TABLE srel_partner_hub');
        $this->addSql('DROP TABLE srel_partner_product');
        $this->addSql('DROP TABLE szon_zone');
        $this->addSql('DROP TABLE szon_zone_product');
        $this->addSql('DROP TABLE szon_zone_type');
        $this->addSql('SET FOREIGN_KEY_CHECKS=1');
    }
}
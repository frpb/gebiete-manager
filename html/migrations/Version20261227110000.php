<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * spst_postal_code_label (Version20261227100000) entfällt wieder: Der Download "vtl" nimmt die Ortsbezeichnung
 * direkt aus den Postleitzahlen der Post (spst_postal_code).
 */
final class Version20261227110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Postleitzahlen: Tabelle spst_postal_code_label entfernen (Bezeichnung kommt aus spst_postal_code)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS spst_postal_code_label');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS spst_postal_code_label (
            pcl_cntcode VARCHAR(2) NOT NULL,
            pcl_plz VARCHAR(10) NOT NULL,
            pcl_label VARCHAR(100) NOT NULL,
            PRIMARY KEY (pcl_cntcode, pcl_plz)
        ) DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci ENGINE = InnoDB');
    }

    public function isTransactional(): bool
    {
        return false;
    }
}

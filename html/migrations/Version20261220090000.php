<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Wann eine Version angelegt wurde (szon_version_info). Grundlage für die Kennzeichnung der Änderungen seit der
 * zuletzt angelegten Version. Vorhandene Versionen bekommen den Zeitpunkt dieser Migration.
 * Ohne Entity: per schema_filter (doctrine.yaml) aus dem Schema-Abgleich ausgenommen, daher IF NOT EXISTS.
 */
final class Version20261220090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Versionen: Zeitpunkt der Anlage';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE IF NOT EXISTS szon_version_info (vin_valid_to DATE NOT NULL, vin_created_at DATETIME NOT NULL, PRIMARY KEY (vin_valid_to)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
        $this->addSql('INSERT IGNORE INTO szon_version_info (vin_valid_to, vin_created_at)
            SELECT DISTINCT zon_valid_to, NOW() FROM szon_zone WHERE zon_valid_to IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE IF EXISTS szon_version_info');
    }
}

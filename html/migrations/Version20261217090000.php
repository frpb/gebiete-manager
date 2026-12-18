<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Internationale Zonen (sizo_international_zone): nur die Tabelle, keine Daten.
 * Die Inhalte kommen per Sicherung/Import bzw. werden in der Anwendung gepflegt.
 */
final class Version20261217090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Internationale Zonen: Tabelle';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('sizo_international_zone')) {
            return;
        }
        $this->addSql('CREATE TABLE sizo_international_zone (izo_id INT AUTO_INCREMENT NOT NULL, izo_cntcode VARCHAR(2) NOT NULL, izo_zip_from VARCHAR(10) NOT NULL, izo_zip_to VARCHAR(10) NOT NULL, izo_zone INT NOT NULL, izo_valid_from DATE NOT NULL, izo_adrid_koop INT DEFAULT 0 NOT NULL, izo_adrid_partner INT DEFAULT 0 NOT NULL, INDEX idx_sizo_international_zone_lookup (izo_cntcode, izo_valid_from), PRIMARY KEY (izo_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE sizo_international_zone');
    }
}

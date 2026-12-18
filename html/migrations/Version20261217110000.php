<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufschläge (ssur_surcharge): nur die Tabelle, keine Daten.
 * Die Inhalte kommen per Sicherung/Import bzw. werden in der Anwendung gepflegt.
 */
final class Version20261217110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufschläge: Tabelle';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($schema->hasTable('ssur_surcharge')) {
            return;
        }
        $this->addSql('CREATE TABLE ssur_surcharge (sur_id INT AUTO_INCREMENT NOT NULL, sur_cntcode VARCHAR(2) NOT NULL, sur_plz VARCHAR(10) DEFAULT NULL, sur_type VARCHAR(10) NOT NULL, sur_value NUMERIC(12, 5) NOT NULL, sur_label VARCHAR(50) NOT NULL, sur_valid_to DATE NOT NULL, INDEX idx_ssur_surcharge_lookup (sur_cntcode, sur_plz), PRIMARY KEY (sur_id)) DEFAULT CHARACTER SET utf8mb4 COLLATE `utf8mb4_general_ci` ENGINE = InnoDB');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE ssur_surcharge');
    }
}

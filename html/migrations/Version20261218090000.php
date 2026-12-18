<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufschläge: Spalte "PLZ bis" (sur_plz_to) für PLZ-Bereiche. Nur Struktur, keine Daten.
 */
final class Version20261218090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufschläge: PLZ bis';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('ssur_surcharge')->hasColumn('sur_plz_to')) {
            $this->addSql('ALTER TABLE ssur_surcharge ADD sur_plz_to VARCHAR(10) DEFAULT NULL AFTER sur_plz');
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ssur_surcharge DROP sur_plz_to');
    }
}

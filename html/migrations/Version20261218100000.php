<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufschläge: eine zwischenzeitlich angelegte Spalte "gültig ab" (sur_valid_from) wieder entfernen. Nur Struktur.
 */
final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufschläge: ohne gültig ab';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if ($schema->getTable('ssur_surcharge')->hasColumn('sur_valid_from')) {
            $this->addSql('ALTER TABLE ssur_surcharge DROP sur_valid_from');
        }
    }

    public function down(Schema $schema): void
    {
    }
}

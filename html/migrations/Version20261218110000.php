<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufschläge: Spalte "gültig ab" (sur_valid_from) entfernen, falls eine frühere Fassung von Version20261218100000
 * sie schon angelegt hat.
 */
final class Version20261218110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufschläge: gültig ab entfernen';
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

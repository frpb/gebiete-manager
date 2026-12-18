<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Internationale Zonen: Adr-ID Koop und Adr-ID Partner werden nicht mehr gebraucht.
 */
final class Version20261217100000 extends AbstractMigration
{
    private const COLUMNS = ['izo_adrid_koop', 'izo_adrid_partner'];

    public function getDescription(): string
    {
        return 'Internationale Zonen: Adr-ID Koop und Adr-ID Partner entfernen';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('sizo_international_zone');
        foreach (self::COLUMNS as $column) {
            if ($table->hasColumn($column)) {
                $this->addSql(sprintf('ALTER TABLE sizo_international_zone DROP COLUMN %s', $column));
            }
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE sizo_international_zone ADD izo_adrid_koop INT DEFAULT 0 NOT NULL, ADD izo_adrid_partner INT DEFAULT 0 NOT NULL');
    }
}

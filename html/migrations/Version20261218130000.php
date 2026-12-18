<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Internationale Zonen versioniert wie Zonen und Aufschläge: izo_valid_to leer = aktueller, bearbeitbarer Stand,
 * ein Datum = gesicherte Version. Für jede vorhandene Zonen-Version ohne internationale Zonen wird eine Kopie des
 * vorhandenen Bestands mit deren Datum angelegt (bei einer leeren Datenbank passiert dabei nichts).
 */
final class Version20261218130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Internationale Zonen: Versionierung über gültig bis';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        if (!$schema->getTable('sizo_international_zone')->hasColumn('izo_valid_to')) {
            $this->addSql('ALTER TABLE sizo_international_zone ADD izo_valid_to DATE DEFAULT NULL');
        }

        $this->addSql(
            'INSERT INTO sizo_international_zone (izo_cntcode, izo_zip_from, izo_zip_to, izo_zone, izo_valid_from, izo_valid_to)
             SELECT z.izo_cntcode, z.izo_zip_from, z.izo_zip_to, z.izo_zone, z.izo_valid_from, v.valid_to
             FROM sizo_international_zone z
             CROSS JOIN (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v
             WHERE z.izo_valid_to IS NULL
               AND NOT EXISTS (SELECT 1 FROM sizo_international_zone x WHERE x.izo_valid_to = v.valid_to)'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM sizo_international_zone WHERE izo_valid_to IS NOT NULL');
        $this->addSql('ALTER TABLE sizo_international_zone DROP izo_valid_to');
    }
}

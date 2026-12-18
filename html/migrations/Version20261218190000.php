<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Standort (Geokoordinaten) je Partner, optional – wird auf der Karte als Punkt dargestellt.
 */
final class Version20261218190000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Partner: Geokoordinaten (rel_lat, rel_lng)';
    }

    public function up(Schema $schema): void
    {
        if ($schema->getTable('srel_partner')->hasColumn('rel_lat')) {
            return;
        }
        $this->addSql('ALTER TABLE srel_partner ADD rel_lat NUMERIC(9, 6) DEFAULT NULL, ADD rel_lng NUMERIC(9, 6) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE srel_partner DROP rel_lat, DROP rel_lng');
    }
}

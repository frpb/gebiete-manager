<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Ehemals eine einmalige Datenbereinigung der internationalen Zonen. Daten gehören nicht in die Migrationen;
 * die Migration bleibt als leerer Schritt erhalten, damit der Migrationsstand vorhandener Systeme stimmt.
 */
final class Version20261218140000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Internationale Zonen: leerer Schritt (ehemals Datenbereinigung)';
    }

    public function up(Schema $schema): void
    {
        $this->write('Nichts zu tun.');
    }

    public function down(Schema $schema): void
    {
    }
}

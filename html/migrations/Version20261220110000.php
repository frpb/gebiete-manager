<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Rolle ROLE_MAP_VIEWER: Benutzer sieht nur die Karte-DE mit den PLZ-Details (MapViewerAccessSubscriber).
 * Nur der Rollenname (Stammdaten der Anwendung), damit sie in der Benutzerverwaltung wählbar ist.
 */
final class Version20261220110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Rolle ROLE_MAP_VIEWER (nur Karte mit Details)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("INSERT IGNORE INTO ausr_role (rol_name) VALUES ('ROLE_MAP_VIEWER')");
    }

    public function down(Schema $schema): void
    {
        $this->addSql("DELETE FROM ausr_role WHERE rol_name = 'ROLE_MAP_VIEWER'");
    }
}

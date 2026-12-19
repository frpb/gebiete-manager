<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Anmeldesperre: Fehlversuche in Folge und Sperre bis (nach 3 falschen Passwörtern für 15 Minuten).
 */
final class Version20261225100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Benutzer: Fehlversuche (usr_failed_logins) und Sperre (usr_locked_until) für die Anmeldung';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ausr_user ADD usr_failed_logins INT DEFAULT 0 NOT NULL, ADD usr_locked_until DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ausr_user DROP usr_failed_logins, DROP usr_locked_until');
    }
}

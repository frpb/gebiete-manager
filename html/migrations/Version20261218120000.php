<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufschläge versioniert wie die Zonen: sur_valid_to leer = aktueller, bearbeitbarer Stand, ein Datum = gesicherte
 * Version. Die bisherigen Einträge (gültig bis 01.01.2100) werden zum aktuellen Stand; für jede bereits vorhandene
 * Zonen-Version ohne Aufschläge wird eine Kopie mit deren Datum angelegt, damit deren Export die Aufschläge enthält.
 */
final class Version20261218120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufschläge: Versionierung über gültig bis (leer = aktuell)';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE ssur_surcharge MODIFY sur_valid_to DATE DEFAULT NULL');
        $this->addSql("UPDATE ssur_surcharge SET sur_valid_to = NULL WHERE sur_valid_to = '2100-01-01'");
        $this->addSql(
            'INSERT INTO ssur_surcharge (sur_cntcode, sur_plz, sur_plz_to, sur_type, sur_value, sur_label, sur_valid_to)
             SELECT s.sur_cntcode, s.sur_plz, s.sur_plz_to, s.sur_type, s.sur_value, s.sur_label, v.valid_to
             FROM ssur_surcharge s
             CROSS JOIN (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v
             WHERE s.sur_valid_to IS NULL
               AND NOT EXISTS (SELECT 1 FROM ssur_surcharge x WHERE x.sur_valid_to = v.valid_to)'
        );
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM ssur_surcharge WHERE sur_valid_to IS NOT NULL');
        $this->addSql("UPDATE ssur_surcharge SET sur_valid_to = '2100-01-01' WHERE sur_valid_to IS NULL");
        $this->addSql('ALTER TABLE ssur_surcharge MODIFY sur_valid_to DATE NOT NULL');
    }
}

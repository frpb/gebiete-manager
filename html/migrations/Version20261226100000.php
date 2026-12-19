<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PLZ-Bereiche: Indizes mit der Version (zon_valid_to) vorne. Alle Versionen liegen in szon_zone; ohne diese Indizes liest
 * jede Abfrage die Zeilen aller Versionen eines Landes und wird mit jeder neuen Version langsamer.
 *   - idx_szon_zone_version:     Listen, Exporte, „Daten holen“, Dashboard (Version + Zonentyp + Land)
 *   - idx_szon_zone_version_plz: PLZ-Details und Karte-DE (Version + Land + PLZ, Zonentyp offen)
 * Es werden keine Daten verändert.
 */
final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PLZ-Bereiche: Indizes je Version (idx_szon_zone_version, idx_szon_zone_version_plz)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX idx_szon_zone_version ON szon_zone (zon_valid_to, zon_ztyid, zon_cntcode, zon_zip_from)');
        $this->addSql('CREATE INDEX idx_szon_zone_version_plz ON szon_zone (zon_valid_to, zon_cntcode, zon_zip_from)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX idx_szon_zone_version ON szon_zone');
        $this->addSql('DROP INDEX idx_szon_zone_version_plz ON szon_zone');
    }
}

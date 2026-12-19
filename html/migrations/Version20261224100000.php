<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * PLZ-Zuordnung: jede PLZ je Land nur noch einmal (Regel in der Datenbank statt nur je PLZ + Ort).
 *
 * Ältere Bestände ("Daten holen" mit dem alten Stand: eine Zeile je PLZ und Ort) werden vorher zusammengeführt:
 *   - behalten wird je Land/PLZ die zuletzt von Hand geänderte Zeile, sonst die erste (kleinste ID) – mit ihren Werten
 *     und Produktausschlüssen,
 *   - ihr Ort wird zu "Ort A, Ort B" (höchstens 60 Zeichen, sonst gekürzt mit "…"),
 *   - die übrigen Zeilen dieser PLZ werden gelöscht (Produktausschlüsse per ON DELETE CASCADE).
 */
final class Version20261224100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'PLZ-Zuordnung: eindeutig je Land und PLZ (uniq_spzo_postal_zone_plz), doppelte Zeilen zusammengeführt';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE spzo_postal_zone DROP INDEX uniq_spzo_postal_zone_place');

        // Zu behaltende Zeile und zusammengefasste Orte je doppelter PLZ.
        $this->addSql("CREATE TEMPORARY TABLE tmp_spzo_keep AS
            SELECT pzo_cntcode AS cntcode, pzo_plz AS plz,
                   CAST(SUBSTRING_INDEX(GROUP_CONCAT(pzo_id ORDER BY pzo_edited_at IS NULL, pzo_edited_at DESC, pzo_id SEPARATOR ','), ',', 1) AS UNSIGNED) AS keep_id,
                   GROUP_CONCAT(DISTINCT pzo_ort ORDER BY pzo_ort SEPARATOR ', ') AS places
            FROM spzo_postal_zone
            GROUP BY pzo_cntcode, pzo_plz
            HAVING COUNT(*) > 1");
        $this->addSql("UPDATE spzo_postal_zone z JOIN tmp_spzo_keep k ON k.keep_id = z.pzo_id
            SET z.pzo_ort = IF(CHAR_LENGTH(k.places) > 60, CONCAT(TRIM(TRAILING ',' FROM TRIM(LEFT(k.places, 59))), '…'), k.places)");
        $this->addSql('DELETE z FROM spzo_postal_zone z JOIN tmp_spzo_keep k ON k.cntcode = z.pzo_cntcode AND k.plz = z.pzo_plz AND k.keep_id <> z.pzo_id');
        $this->addSql('DROP TEMPORARY TABLE tmp_spzo_keep');

        $this->addSql('ALTER TABLE spzo_postal_zone ADD UNIQUE INDEX uniq_spzo_postal_zone_plz (pzo_cntcode, pzo_plz)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE spzo_postal_zone DROP INDEX uniq_spzo_postal_zone_plz');
        $this->addSql('ALTER TABLE spzo_postal_zone ADD UNIQUE INDEX uniq_spzo_postal_zone_place (pzo_cntcode, pzo_plz, pzo_ort)');
    }
}

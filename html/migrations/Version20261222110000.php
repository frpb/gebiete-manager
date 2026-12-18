<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Länderkennzeichen Großbritannien: GB statt UK – so erwartet es der Geo-Service (GEO.DORT_ORT.ORT_STAID).
 * Nur wenn noch der von Version20261222100000 gesetzte Wert UK eingetragen ist.
 */
final class Version20261222110000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Länderkennzeichen GB statt UK (Geo-Service)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("UPDATE scnt_country SET cnt_plate_code = 'GB' WHERE cnt_code = 'GB' AND cnt_plate_code = 'UK'");
    }

    public function down(Schema $schema): void
    {
    }
}

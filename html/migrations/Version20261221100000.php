<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Aufschläge je Partner: ssur_surcharge.sur_relid (Zustellpartner, gilt in allen seinen Gebieten);
 * das Land ist dafür leer (sur_cntcode nullable).
 */
final class Version20261221100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Aufschläge je Partner (sur_relid), Land optional';
    }

    public function up(Schema $schema): void
    {
        if ($schema->getTable('ssur_surcharge')->hasColumn('sur_relid')) {
            return;
        }
        $this->addSql('ALTER TABLE ssur_surcharge ADD sur_relid INT DEFAULT NULL, CHANGE sur_cntcode sur_cntcode VARCHAR(2) DEFAULT NULL');
        $this->addSql('ALTER TABLE ssur_surcharge ADD CONSTRAINT FK_A0F39B717D7FFC1F FOREIGN KEY (sur_relid) REFERENCES srel_partner (rel_id)');
        $this->addSql('CREATE INDEX IDX_A0F39B717D7FFC1F ON ssur_surcharge (sur_relid)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DELETE FROM ssur_surcharge WHERE sur_cntcode IS NULL');
        $this->addSql('ALTER TABLE ssur_surcharge DROP FOREIGN KEY FK_A0F39B717D7FFC1F');
        $this->addSql('DROP INDEX IDX_A0F39B717D7FFC1F ON ssur_surcharge');
        $this->addSql('ALTER TABLE ssur_surcharge DROP sur_relid, CHANGE sur_cntcode sur_cntcode VARCHAR(2) NOT NULL');
    }
}

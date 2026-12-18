<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Internationale Zonen ohne "gültig ab": je Stand (aktuell = izo_valid_to leer, sonst je gesicherter Version) nur
 * noch eine Zone je PLZ. Gewählt wird je PLZ der neueste Eintrag (größtes "gültig ab", auch künftige – z. B. NL/DK
 * ab 01.01.2027), bei gleichem Datum der engere Bereich. Die Bereiche werden zugeschnitten und gleiche Nachbarn
 * zusammengefasst; verkehrte Bereiche entfallen. Danach wird die Spalte izo_valid_from entfernt.
 */
final class Version20261218160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Internationale Zonen: eine Zone je PLZ, gültig ab entfernen';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $table = $schema->getTable('sizo_international_zone');
        if (!$table->hasColumn('izo_valid_from')) {
            return;
        }

        $stands = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT izo_cntcode AS country, izo_zip_from AS zip_from, izo_zip_to AS zip_to, izo_zone AS zone,
                    izo_valid_from AS valid_from, izo_valid_to AS valid_to
             FROM sizo_international_zone'
        ) as $row) {
            $from = (string) $row['zip_from'];
            $to = (string) $row['zip_to'];
            $this->abortIf(!ctype_digit($from) || !ctype_digit($to) || \strlen($from) !== \strlen($to),
                sprintf('Nicht numerische PLZ %s %s–%s, abgebrochen.', $row['country'], $from, $to));
            if ((int) $to < (int) $from) {
                continue;
            }
            $stands[(string) ($row['valid_to'] ?? '')][(string) $row['country']][] = [
                'from' => (int) $from, 'to' => (int) $to, 'len' => \strlen($from),
                'zone' => (int) $row['zone'], 'validFrom' => (string) $row['valid_from'],
            ];
        }

        $values = [];
        foreach ($stands as $validTo => $countries) {
            foreach ($countries as $country => $zones) {
                foreach (self::consolidate($zones) as $zone) {
                    $values[] = sprintf('(%s, %s, %s, %d, %s)',
                        $this->connection->quote($country),
                        $this->connection->quote(str_pad((string) $zone['from'], $zone['len'], '0', STR_PAD_LEFT)),
                        $this->connection->quote(str_pad((string) $zone['to'], $zone['len'], '0', STR_PAD_LEFT)),
                        $zone['zone'],
                        '' === $validTo ? 'NULL' : $this->connection->quote($validTo));
                }
            }
        }

        $this->addSql('DELETE FROM sizo_international_zone');
        if ($table->hasIndex('idx_sizo_international_zone_lookup')) {
            $this->addSql('DROP INDEX idx_sizo_international_zone_lookup ON sizo_international_zone');
        }
        $this->addSql('ALTER TABLE sizo_international_zone DROP izo_valid_from');
        $this->addSql('CREATE INDEX idx_sizo_international_zone_lookup ON sizo_international_zone (izo_cntcode, izo_valid_to)');
        foreach (array_chunk($values, 500) as $chunk) {
            $this->addSql('INSERT INTO sizo_international_zone (izo_cntcode, izo_zip_from, izo_zip_to, izo_zone, izo_valid_to) VALUES '.implode(', ', $chunk));
        }
        $this->write(sprintf('%d Einträge nach dem Zusammenfassen.', \count($values)));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('"Gültig ab" lässt sich nur aus der Sicherung zurückholen.');
    }

    /**
     * Je PLZ der neueste Eintrag (bei gleichem Datum der engere), zu Bereichen zusammengefasst.
     *
     * @param list<array{from: int, to: int, len: int, zone: int, validFrom: string}> $zones
     *
     * @return list<array{from: int, to: int, len: int, zone: int}>
     */
    private static function consolidate(array $zones): array
    {
        $cuts = [];
        foreach ($zones as $zone) {
            $cuts[$zone['from']] = true;
            $cuts[$zone['to'] + 1] = true;
        }
        $cuts = array_keys($cuts);
        sort($cuts);

        $result = [];
        for ($i = 0, $n = \count($cuts) - 1; $i < $n; ++$i) {
            [$segFrom, $segTo] = [$cuts[$i], $cuts[$i + 1] - 1];
            $best = null;
            foreach ($zones as $zone) {
                if ($zone['from'] > $segFrom || $zone['to'] < $segTo) {
                    continue;
                }
                if (null === $best || $zone['validFrom'] > $best['validFrom']
                    || ($zone['validFrom'] === $best['validFrom'] && $zone['to'] - $zone['from'] < $best['to'] - $best['from'])) {
                    $best = $zone;
                }
            }
            if (null === $best) {
                continue;
            }
            $last = \count($result) - 1;
            if ($last >= 0 && $result[$last]['to'] === $segFrom - 1 && $result[$last]['zone'] === $best['zone']) {
                $result[$last]['to'] = $segTo;

                continue;
            }
            $result[] = ['from' => $segFrom, 'to' => $segTo, 'len' => $best['len'], 'zone' => $best['zone']];
        }

        return $result;
    }
}

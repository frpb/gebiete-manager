<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Internationale Zonen bereinigen (nur aktueller Stand, izo_valid_to leer): je Land und PLZ bleibt nur die heute
 * gültige Zone – der neueste Stand mit "gültig ab" bis heute, Lücken aus älteren Ständen, bei gleichem Datum der
 * engere Bereich (wie im osl_gebiete-Export). Die Bereiche werden passend zugeschnitten und behalten das "gültig ab"
 * ihres Standes. Künftige Stände ("gültig ab" nach heute) und gesicherte Versionen bleiben unverändert;
 * verkehrte Bereiche (PLZ bis vor PLZ von) entfallen.
 */
final class Version20261218150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Internationale Zonen: nur heute gültigen Stand behalten';
    }

    public function isTransactional(): bool
    {
        return false;
    }

    public function up(Schema $schema): void
    {
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');
        $rows = $this->connection->fetchAllAssociative(
            'SELECT izo_cntcode AS country, izo_zip_from AS zip_from, izo_zip_to AS zip_to, izo_zone AS zone, izo_valid_from AS valid_from
             FROM sizo_international_zone WHERE izo_valid_to IS NULL AND izo_valid_from <= ?',
            [$today],
        );

        $byCountry = [];
        foreach ($rows as $row) {
            $from = (string) $row['zip_from'];
            $to = (string) $row['zip_to'];
            if (!ctype_digit($from) || !ctype_digit($to) || \strlen($from) !== \strlen($to)) {
                $this->abortIf(true, sprintf('Nicht numerische PLZ %s %s–%s, Bereinigung abgebrochen.', $row['country'], $from, $to));
            }
            if ((int) $to < (int) $from) {
                continue;
            }
            $byCountry[(string) $row['country']][] = ['from' => (int) $from, 'to' => (int) $to, 'len' => \strlen($from),
                'zone' => (int) $row['zone'], 'validFrom' => (string) $row['valid_from']];
        }

        $result = [];
        foreach ($byCountry as $country => $zones) {
            $cuts = [];
            foreach ($zones as $zone) {
                $cuts[$zone['from']] = true;
                $cuts[$zone['to'] + 1] = true;
            }
            $cuts = array_keys($cuts);
            sort($cuts);

            $previous = null;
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
                    $previous = null;

                    continue;
                }
                if (null !== $previous && $previous['to'] === $segFrom - 1
                    && $previous['zone'] === $best['zone'] && $previous['validFrom'] === $best['validFrom']) {
                    $result[$country][\count($result[$country]) - 1]['to'] = $segTo;
                    $previous['to'] = $segTo;

                    continue;
                }
                $previous = ['from' => $segFrom, 'to' => $segTo, 'zone' => $best['zone'], 'validFrom' => $best['validFrom'], 'len' => $best['len']];
                $result[$country][] = $previous;
            }
        }

        $this->addSql('DELETE FROM sizo_international_zone WHERE izo_valid_to IS NULL AND izo_valid_from <= ?', [$today]);
        $values = [];
        foreach ($result as $country => $list) {
            foreach ($list as $zone) {
                $values[] = sprintf('(%s, %s, %s, %d, %s, NULL)',
                    $this->connection->quote($country),
                    $this->connection->quote(str_pad((string) $zone['from'], $zone['len'], '0', STR_PAD_LEFT)),
                    $this->connection->quote(str_pad((string) $zone['to'], $zone['len'], '0', STR_PAD_LEFT)),
                    $zone['zone'],
                    $this->connection->quote($zone['validFrom']));
            }
        }
        foreach (array_chunk($values, 500) as $chunk) {
            $this->addSql('INSERT INTO sizo_international_zone (izo_cntcode, izo_zip_from, izo_zip_to, izo_zone, izo_valid_from, izo_valid_to) VALUES '.implode(', ', $chunk));
        }
        $this->write(sprintf('%d Einträge (Stand bis %s) durch %d bereinigte Einträge ersetzt.', \count($rows), $today, \count($values)));
    }

    public function down(Schema $schema): void
    {
        $this->throwIrreversibleMigrationException('Ältere Stände lassen sich nur aus der Sicherung zurückholen.');
    }
}

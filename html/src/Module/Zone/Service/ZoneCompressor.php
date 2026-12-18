<?php

namespace App\Module\Zone\Service;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * "Bereiche komprimieren" in PLZ-Bereiche: fasst im aktuellen Bestand (gültig bis leer) eines Zonentyps und Landes
 * direkt aneinandergrenzende Bereiche mit genau gleichem Wert zu einem Bereich zusammen.
 *
 *   10000–10999 = 24, 11000–11499 = 24  →  10000–11499 = 24
 *
 * Regeln (damit sich für keine PLZ etwas ändert):
 * - "Gleicher Wert" = gleicher Wert, gleicher Partner und gleiche Produkte.
 * - Nur lückenlos aneinandergrenzend (bis + 1 = nächstes von); Lücken und Überschneidungen werden nicht überbrückt.
 * - Nur rein numerische PLZ gleicher Länge (nur dort lässt sich "PLZ + 1" bilden).
 * - Überschneidet eine andere Zone den zusammengefassten Bereich, bleibt die Kette unverändert (sonst könnte sich
 *   ändern, welche Zone als engste gilt).
 * - Der erste Bereich der Kette wird verlängert, die übrigen gelöscht.
 */
final class ZoneCompressor
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Was komprimiert würde, ohne etwas zu ändern.
     *
     * @return array{zones: int, chains: int, after: int}
     */
    public function preview(string $type, string $country): array
    {
        $zones = $this->load($type, $country);
        $chains = $this->chains($zones);

        return [
            'zones' => \count($zones),
            'chains' => \count($chains),
            'after' => \count($zones) - array_sum(array_map(static fn (array $chain): int => \count($chain) - 1, $chains)),
        ];
    }

    /**
     * @return array{before: int, after: int, chains: int}
     */
    public function compress(string $type, string $country): array
    {
        return $this->connection->transactional(function () use ($type, $country): array {
            $zones = $this->load($type, $country);
            $chains = $this->chains($zones);
            foreach ($chains as $chain) {
                $first = $chain[0];
                $last = $chain[\count($chain) - 1];
                $remove = array_map(static fn (array $zone): int => $zone['id'], \array_slice($chain, 1));

                $this->connection->update('szon_zone', [
                    'zon_zip_to' => $last['to'],
                    'zon_valid_from' => min(array_column($chain, 'validFrom')),
                ], ['zon_zonid' => $first['id']]);
                $this->connection->executeStatement('DELETE FROM szon_zone_product WHERE zzp_zonid IN (?)', [$remove], [ArrayParameterType::INTEGER]);
                $this->connection->executeStatement('DELETE FROM szon_zone WHERE zon_zonid IN (?)', [$remove], [ArrayParameterType::INTEGER]);
            }

            $removed = array_sum(array_map(static fn (array $chain): int => \count($chain) - 1, $chains));

            return ['before' => \count($zones), 'after' => \count($zones) - $removed, 'chains' => \count($chains)];
        });
    }

    /**
     * @return list<array{id: int, from: string, to: string, validFrom: string, signature: string}>
     */
    private function load(string $type, string $country): array
    {
        $products = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT l.zzp_zonid AS id, l.zzp_prdcode AS code FROM szon_zone_product l JOIN szon_zone z ON z.zon_zonid = l.zzp_zonid
             WHERE z.zon_ztyid = ? AND z.zon_cntcode = ? AND z.zon_valid_to IS NULL',
            [$type, $country],
        ) as $link) {
            $products[(int) $link['id']][] = (string) $link['code'];
        }

        $zones = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT zon_zonid AS id, zon_zip_from AS zip_from, zon_zip_to AS zip_to, zon_value AS value, zon_relid AS relid, zon_valid_from AS valid_from
             FROM szon_zone WHERE zon_ztyid = ? AND zon_cntcode = ? AND zon_valid_to IS NULL',
            [$type, $country],
        ) as $row) {
            $id = (int) $row['id'];
            $codes = $products[$id] ?? [];
            sort($codes);
            $from = (string) $row['zip_from'];
            $zones[] = [
                'id' => $id,
                'from' => $from,
                'to' => '' !== (string) ($row['zip_to'] ?? '') ? (string) $row['zip_to'] : $from,
                'validFrom' => (string) $row['valid_from'],
                'signature' => json_encode([(string) ($row['value'] ?? ''), (string) ($row['relid'] ?? ''), $codes]),
            ];
        }
        usort($zones, static fn (array $a, array $b): int => [self::pad($a['from']), self::pad($a['to']), $a['id']] <=> [self::pad($b['from']), self::pad($b['to']), $b['id']]);

        return $zones;
    }

    /**
     * Ketten aus mindestens zwei lückenlos aneinandergrenzenden Zonen mit gleichem Wert.
     *
     * @param list<array{id: int, from: string, to: string, validFrom: string, signature: string}> $zones
     *
     * @return list<list<array{id: int, from: string, to: string, validFrom: string, signature: string}>>
     */
    private function chains(array $zones): array
    {
        $chains = [];
        $chain = [];
        foreach ($zones as $zone) {
            $previous = $chain[\count($chain) - 1] ?? null;
            if (null !== $previous && self::adjacent($previous, $zone) && $previous['signature'] === $zone['signature']) {
                $chain[] = $zone;
                continue;
            }
            $chains[] = $chain;
            $chain = [$zone];
        }
        $chains[] = $chain;

        return array_values(array_filter($chains, function (array $chain) use ($zones): bool {
            if (\count($chain) < 2) {
                return false;
            }
            // Keine fremde Zone darf den zusammengefassten Bereich berühren.
            $ids = array_flip(array_column($chain, 'id'));
            $from = self::pad($chain[0]['from']);
            $to = self::pad($chain[\count($chain) - 1]['to']);
            foreach ($zones as $other) {
                if (!isset($ids[$other['id']]) && self::pad($other['from']) <= $to && $from <= self::pad($other['to'])) {
                    return false;
                }
            }

            return true;
        }));
    }

    /** b beginnt direkt hinter a (beide numerisch, gleiche Länge). */
    private static function adjacent(array $a, array $b): bool
    {
        $length = \strlen($a['from']);
        foreach ([$a['from'], $a['to'], $b['from'], $b['to']] as $zip) {
            if (!ctype_digit($zip) || \strlen($zip) !== $length) {
                return false;
            }
        }

        return (int) $a['from'] <= (int) $a['to'] && (int) $b['from'] === (int) $a['to'] + 1;
    }

    private static function pad(string $zip): string
    {
        return str_pad($zip, 10, '0', STR_PAD_LEFT);
    }
}

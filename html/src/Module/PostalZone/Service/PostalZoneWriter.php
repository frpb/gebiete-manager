<?php

namespace App\Module\PostalZone\Service;

use App\Module\Zone\Entity\Zone;
use Doctrine\DBAL\Connection;

/**
 * "Daten schreiben": schreibt die PLZ-Zuordnung eines Landes in den aktuellen Zonenbestand (gültig bis leer)
 * zurück, getrennt nach Zonentyp. Je gewähltem Typ werden die aktuellen Zonen dieses Typs und Landes
 * komplett ersetzt; gesicherte Versionen und andere Länder bleiben unberührt.
 *
 * Bereiche: Die PLZ des Landes werden aufsteigend durchlaufen; lückenlos aufeinanderfolgende PLZ (PLZ + 1) mit gleichem Wert
 * ergeben einen Bereich (PLZ von = erste, PLZ bis = letzte PLZ; Einzel-PLZ mit PLZ bis = PLZ von).
 * Eine PLZ ohne Wert oder eine Lücke (PLZ, die nicht in der Zuordnung steht, z. B. 01098) beendet den Bereich –
 * so umfasst keine Zone PLZ, die es nicht gibt.
 *
 * Mehrere Orte einer PLZ mit unterschiedlichen Werten lassen sich in Zonen nicht abbilden: es gilt der Wert
 * der meisten Orte (bei Gleichstand der des alphabetisch ersten Orts); solche PLZ werden gemeldet.
 *
 * Alle Werte werden so geschrieben, wie sie in der PLZ-Zuordnung stehen (auch die Laufzeit Abholung).
 */
final class PostalZoneWriter
{
    /** Zonentyp => Bezeichnung (Reihenfolge = Anzeige). */
    public const TYPES = [
        PostalZoneTakeover::TYPE_DELIVERY_PARTNER => 'Verteilergebiet Zustellung',
        PostalZoneTakeover::TYPE_PICKUP_PARTNER => 'Verteilergebiet Abholung',
        PostalZoneTakeover::TYPE_DELIVERY_HOURS => 'Laufzeit Zustellung',
        PostalZoneTakeover::TYPE_PICKUP_HOURS => 'Laufzeit Abholung',
        PostalZoneTakeover::TYPE_PRODUCTS => 'Produktausschluss',
    ];

    private const BATCH_SIZE = 500;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Länder mit PLZ-Zuordnung (nur diese können geschrieben werden).
     *
     * @return list<string>
     */
    public function availableCountries(): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT DISTINCT pzo_cntcode FROM spzo_postal_zone ORDER BY pzo_cntcode'));
    }

    /**
     * @param list<string> $types Zonentypen aus self::TYPES
     *
     * @return array<string, array{deleted: int, created: int, conflicts: list<string>}> je Zonentyp
     */
    public function write(string $country, array $types): array
    {
        if (!in_array($country, $this->availableCountries(), true)) {
            throw new \DomainException(sprintf('Für das Land %s gibt es keine PLZ-Zuordnung.', $country));
        }
        $types = array_values(array_intersect(array_keys(self::TYPES), $types));
        if ([] === $types) {
            throw new \DomainException('Bitte mindestens einen Zonentyp wählen.');
        }
        $missing = array_diff($types, array_map('strval', $this->connection->fetchFirstColumn('SELECT zty_ztyid FROM szon_zone_type')));
        if ([] !== $missing) {
            throw new \DomainException(sprintf('Den Zonentyp %s gibt es nicht.', implode(', ', $missing)));
        }

        $places = $this->loadPlaces($country);

        return $this->connection->transactional(function () use ($country, $types, $places): array {
            $result = [];
            foreach ($types as $type) {
                [$values, $conflicts] = $this->valuesPerPlz($places, $type);
                $ranges = $this->ranges($values);

                $this->connection->executeStatement(
                    'DELETE FROM szon_zone_product WHERE zzp_zonid IN (SELECT zon_zonid FROM szon_zone WHERE zon_ztyid = ? AND zon_cntcode = ? AND zon_valid_to IS NULL)',
                    [$type, $country],
                );
                $deleted = (int) $this->connection->executeStatement(
                    'DELETE FROM szon_zone WHERE zon_ztyid = ? AND zon_cntcode = ? AND zon_valid_to IS NULL',
                    [$type, $country],
                );
                $this->insertZones($type, $country, $ranges);

                $result[$type] = ['deleted' => $deleted, 'created' => count($ranges), 'conflicts' => $conflicts];
            }

            return $result;
        });
    }

    /**
     * PLZ-Zuordnung eines Landes leeren – nach dem Schreiben aller Zonentypen: Die Werte stehen dann in den Zonen
     * (die Quelle für Exporte, Karte und Versionen); "Daten holen" baut die Liste bei Bedarf neu auf.
     *
     * @return int Anzahl der entfernten Zeilen
     */
    /**
     * Die komplette PLZ-Zuordnung (alle Länder) leeren, z. B. nach dem Anlegen einer neuen Version: Bearbeitet wird
     * danach erst wieder nach "Daten holen" aus dem aktuellen Bestand. Gespeicherte Entfernungen bleiben erhalten.
     *
     * @return int Anzahl der entfernten Zeilen
     */
    public function clearAll(): int
    {
        return $this->connection->transactional(function (): int {
            $this->connection->executeStatement('DELETE FROM spzo_postal_zone_product');

            return (int) $this->connection->executeStatement('DELETE FROM spzo_postal_zone');
        });
    }

    public function clear(string $country): int
    {
        return $this->connection->transactional(function () use ($country): int {
            $this->connection->executeStatement(
                'DELETE FROM spzo_postal_zone_product WHERE pzp_pzoid IN (SELECT pzo_id FROM spzo_postal_zone WHERE pzo_cntcode = ?)',
                [$country],
            );

            return (int) $this->connection->executeStatement('DELETE FROM spzo_postal_zone WHERE pzo_cntcode = ?', [$country]);
        });
    }

    /**
     * Alle Zeilen des Landes, sortiert nach PLZ (numerisch-gleich lang) und Ort.
     *
     * @return array<string, list<array{ort: string, values: array<string, int|string|null>}>> PLZ => Orte
     */
    private function loadPlaces(string $country): array
    {
        $products = [];
        foreach ($this->connection->iterateNumeric(
            'SELECT l.pzp_pzoid, l.pzp_prdcode FROM spzo_postal_zone_product l JOIN spzo_postal_zone z ON z.pzo_id = l.pzp_pzoid WHERE z.pzo_cntcode = ?',
            [$country],
        ) as [$id, $code]) {
            $products[(int) $id][] = (string) $code;
        }

        $places = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT pzo_id, pzo_plz, pzo_ort, pzo_delivery_hours, pzo_pickup_hours, pzo_delivery_relid, pzo_pickup_relid FROM spzo_postal_zone WHERE pzo_cntcode = ?',
            [$country],
        ) as $row) {
            $codes = $products[(int) $row['pzo_id']] ?? [];
            sort($codes);
            $delivery = null === $row['pzo_delivery_hours'] ? null : (int) $row['pzo_delivery_hours'];
            $pickup = null === $row['pzo_pickup_hours'] ? null : (int) $row['pzo_pickup_hours'];
            $places[(string) $row['pzo_plz']][] = [
                'ort' => (string) $row['pzo_ort'],
                'values' => [
                    PostalZoneTakeover::TYPE_DELIVERY_PARTNER => null === $row['pzo_delivery_relid'] ? null : (int) $row['pzo_delivery_relid'],
                    PostalZoneTakeover::TYPE_PICKUP_PARTNER => null === $row['pzo_pickup_relid'] ? null : (int) $row['pzo_pickup_relid'],
                    PostalZoneTakeover::TYPE_DELIVERY_HOURS => $delivery,
                    PostalZoneTakeover::TYPE_PICKUP_HOURS => $pickup,
                    PostalZoneTakeover::TYPE_PRODUCTS => [] === $codes ? null : implode('|', $codes),
                ],
            ];
        }
        uksort($places, static fn (string $a, string $b): int => [self::pad($a), $a] <=> [self::pad($b), $b]);

        return $places;
    }

    /**
     * Ein Wert je PLZ; bei Orten mit unterschiedlichen Werten der häufigste.
     *
     * @param array<string, list<array{ort: string, values: array<string, int|string|null>}>> $places
     *
     * @return array{0: array<string, int|string|null>, 1: list<string>} PLZ => Wert, PLZ mit Widerspruch
     */
    private function valuesPerPlz(array $places, string $type): array
    {
        $values = [];
        $conflicts = [];
        foreach ($places as $plz => $orte) {
            usort($orte, static fn (array $a, array $b): int => strcmp($a['ort'], $b['ort']));
            $counts = [];
            foreach ($orte as $ort) {
                $key = serialize($ort['values'][$type]);
                $counts[$key] = ($counts[$key] ?? 0) + 1;
            }
            // arsort ist stabil: bei Gleichstand bleibt der Wert des alphabetisch ersten Orts vorn.
            arsort($counts);
            $values[(string) $plz] = unserialize((string) array_key_first($counts));
            if (count($counts) > 1) {
                $conflicts[] = (string) $plz;
            }
        }

        return [$values, $conflicts];
    }

    /**
     * Aufeinanderfolgende PLZ mit gleichem Wert zu Bereichen zusammenfassen – nur lückenlos: Fehlt eine PLZ in der
     * Zuordnung (z. B. 01098 zwischen 01097 und 01099, die es nicht gibt), endet der Bereich davor und hinter der
     * Lücke beginnt ein neuer (01097–01097, 01099–…). So deckt ein Bereich keine PLZ ab, die nicht in der Liste steht.
     * Nicht rein numerische PLZ (z. B. NL "1011 AB") lassen sich nicht hochzählen: dort wie bisher nach Reihenfolge.
     *
     * @param array<string, int|string|null> $values PLZ (sortiert) => Wert
     *
     * @return list<array{from: string, to: string, value: int|string}>
     */
    private function ranges(array $values): array
    {
        $ranges = [];
        $current = null;
        foreach ($values as $plz => $value) {
            $plz = (string) $plz;
            if (null !== $current && $value === $current['value'] && self::follows($current['to'], $plz)) {
                $current['to'] = $plz;
                continue;
            }
            if (null !== $current) {
                $ranges[] = $current;
            }
            $current = null === $value ? null : ['from' => $plz, 'to' => $plz, 'value' => $value];
        }
        if (null !== $current) {
            $ranges[] = $current;
        }

        return $ranges;
    }

    /**
     * @param list<array{from: string, to: string, value: int|string}> $ranges
     */
    private function insertZones(string $type, string $country, array $ranges): void
    {
        $isPartner = in_array($type, [PostalZoneTakeover::TYPE_DELIVERY_PARTNER, PostalZoneTakeover::TYPE_PICKUP_PARTNER], true);

        if (PostalZoneTakeover::TYPE_PRODUCTS === $type) {
            // Produktzonen einzeln anlegen (die ID wird für die Produktverweise gebraucht).
            foreach ($ranges as $range) {
                $this->connection->insert('szon_zone', [
                    'zon_ztyid' => $type, 'zon_cntcode' => $country, 'zon_zip_from' => $range['from'], 'zon_zip_to' => $range['to'],
                    'zon_valid_from' => Zone::DEFAULT_VALID_FROM, 'zon_valid_to' => null, 'zon_value' => null, 'zon_relid' => null,
                ]);
                $zoneId = (int) $this->connection->lastInsertId();
                foreach (explode('|', (string) $range['value']) as $code) {
                    $this->connection->insert('szon_zone_product', ['zzp_zonid' => $zoneId, 'zzp_prdcode' => $code]);
                }
            }

            return;
        }

        foreach (array_chunk($ranges, self::BATCH_SIZE) as $chunk) {
            $params = [];
            foreach ($chunk as $range) {
                array_push(
                    $params,
                    $type,
                    $country,
                    $range['from'],
                    $range['to'],
                    Zone::DEFAULT_VALID_FROM,
                    $isPartner ? null : (string) $range['value'],
                    $isPartner ? $range['value'] : null,
                );
            }
            $this->connection->executeStatement(
                'INSERT INTO szon_zone (zon_ztyid, zon_cntcode, zon_zip_from, zon_zip_to, zon_valid_from, zon_valid_to, zon_value, zon_relid) VALUES '
                .implode(', ', array_fill(0, count($chunk), '(?, ?, ?, ?, ?, NULL, ?, ?)')),
                $params,
            );
        }
    }

    /** Schließt $next direkt an $previous an (PLZ + 1, gleiche Länge)? Nicht numerische PLZ: immer (Reihenfolge). */
    private static function follows(string $previous, string $next): bool
    {
        if (!ctype_digit($previous) || !ctype_digit($next)) {
            return !ctype_digit($previous) && !ctype_digit($next);
        }

        return \strlen($previous) === \strlen($next) && (int) $next === (int) $previous + 1;
    }

    private static function pad(string $zip): string
    {
        return str_pad($zip, 10, '0', STR_PAD_LEFT);
    }
}

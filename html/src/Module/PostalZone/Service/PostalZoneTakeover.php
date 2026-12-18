<?php

namespace App\Module\PostalZone\Service;

use Doctrine\DBAL\Connection;

/**
 * "Aus Zonen übernehmen": baut die PLZ-Zuordnung eines Landes (oder aller Länder mit Postleitzahlen) neu auf.
 *
 *  - Zeilen: DISTINCT Land / PLZ / Ort (ONAME) aus den Postleitzahlen der Post (spst_postal_code),
 *    nur Zustell-PLZ (PLZ-Art "Zustellung" bzw. "Zustellung und Postfach"); Postfach-, Großempfänger-
 *    und Aktions-PLZ werden nicht übernommen.
 *  - Werte: nur aus dem aktuellen Zonenbestand (gültig bis leer); gesicherte Versionen werden nicht gelesen,
 *    je PLZ der Zonen-Bereich, in dem die PLZ liegt (Vergleich wie im Download auf 10 Stellen aufgefüllt):
 *      OSL-LAUFZ-DELIVERY / OSL-LAUFZ-PICKUP → Laufzeit in Stunden, jeweils genau wie in den Zonen hinterlegt,
 *      OSL-V-GEB / OSL-AB-GEB                → Systempartner,
 *      OSL-PROD                              → alle Produkte aller passenden Bereiche.
 *    Liegt eine PLZ in mehreren Bereichen desselben Typs, gilt der engste (der zuletzt beginnende);
 *    unterschiedliche Werte werden als "mehrdeutig" gezählt (nicht bei Produkten: die werden vereinigt).
 *  - Vorher wird immer der komplette bisherige Bestand geleert (alle Länder, auch von Hand geänderte Zeilen),
 *    danach enthält die Liste nur die geholten Länder.
 *    Alles in einer Transaktion: bei einem Fehler bleibt der alte Stand erhalten.
 */
final class PostalZoneTakeover
{
    public const TYPE_DELIVERY_HOURS = 'OSL-LAUFZ-DELIVERY';
    public const TYPE_PICKUP_HOURS = 'OSL-LAUFZ-PICKUP';
    public const TYPE_PRODUCTS = 'OSL-PROD';
    public const TYPE_DELIVERY_PARTNER = 'OSL-V-GEB';
    public const TYPE_PICKUP_PARTNER = 'OSL-AB-GEB';

    /** Zonentyp => Spalte in spzo_postal_zone (Produkte stehen in der Zuordnungstabelle). */
    private const COLUMNS = [
        self::TYPE_DELIVERY_HOURS => 'pzo_delivery_hours',
        self::TYPE_PICKUP_HOURS => 'pzo_pickup_hours',
        self::TYPE_DELIVERY_PARTNER => 'pzo_delivery_relid',
        self::TYPE_PICKUP_PARTNER => 'pzo_pickup_relid',
    ];

    /** Übernommen werden nur PLZ, deren Art so beginnt: "Zustellung", "Zustellung und Postfach". */
    public const DELIVERY_ART_PREFIX = 'Zustellung';

    private const BATCH_SIZE = 500;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Länder, für die Postleitzahlen vorliegen (nur diese können übernommen werden).
     *
     * @return list<string>
     */
    public function availableCountries(): array
    {
        return array_map('strval', $this->connection->fetchFirstColumn('SELECT DISTINCT pst_cntcode FROM spst_postal_code ORDER BY pst_cntcode'));
    }

    /**
     * Holt die Werte immer aus dem aktuellen Zonenbestand (gültig bis leer) – gesicherte Versionen werden nie gelesen.
     *
     * @param ?string $country Land; null = alle Länder mit Postleitzahlen
     *
     * @return array{rows: int, deleted: int, countries: list<string>, filled: array<string, int>, ambiguous: array<string, int>}
     */
    public function takeOver(?string $country = null): array
    {
        $available = $this->availableCountries();
        if (null !== $country && !in_array($country, $available, true)) {
            throw new \DomainException(sprintf('Für das Land %s liegen keine Postleitzahlen vor.', $country));
        }
        $countries = null === $country ? $available : [$country];
        $validTo = null;

        return $this->connection->transactional(function () use ($validTo, $countries): array {
            $result = ['rows' => 0, 'deleted' => 0, 'countries' => $countries, 'filled' => [], 'ambiguous' => []];
            foreach ([...array_keys(self::COLUMNS), self::TYPE_PRODUCTS] as $type) {
                $result['filled'][$type] = 0;
                $result['ambiguous'][$type] = 0;
            }
            $takenAt = (new \DateTimeImmutable())->format('Y-m-d H:i:s');

            // Vorher immer den kompletten Bestand leeren (alle Länder, auch von Hand geänderte Zeilen).
            $this->connection->executeStatement('DELETE FROM spzo_postal_zone_product');
            $result['deleted'] = (int) $this->connection->executeStatement('DELETE FROM spzo_postal_zone');

            foreach ($countries as $country) {
                $places = $this->connection->fetchAllNumeric(
                    'SELECT DISTINCT pst_plz, pst_oname FROM spst_postal_code WHERE pst_cntcode = ? AND pst_plz_art LIKE ? ORDER BY pst_plz, pst_oname',
                    [$country, self::DELIVERY_ART_PREFIX.'%'],
                );
                // Je Zonentyp ein "Sweep" über die sortierten PLZ: Bereiche werden aktiv, sobald die PLZ ihren
                // Anfang erreicht, und fallen weg, sobald die PLZ hinter ihrem Ende liegt.
                $sweeps = [];
                foreach ([...array_keys(self::COLUMNS), self::TYPE_PRODUCTS] as $type) {
                    $sweeps[$type] = ['zones' => $this->loadZones($type, $country, $validTo), 'next' => 0, 'active' => []];
                }

                $values = [];
                $products = [];
                $lastKey = null;
                $resolved = [];
                foreach ($places as [$plz, $ort]) {
                    $key = self::pad((string) $plz);
                    if ($key !== $lastKey) {
                        $resolved = [];
                        foreach ($sweeps as $type => &$sweep) {
                            $matches = $this->advance($sweep, $key);
                            if (self::TYPE_PRODUCTS === $type) {
                                $codes = array_values(array_unique(array_merge([], ...array_column($matches, 'products'))));
                                // Produktausschlüsse überlappender Bereiche ergänzen sich (kein Widerspruch).
                                $resolved[$type] = $codes;
                            } else {
                                // Engster Bereich: spätester Anfang, dann frühestes Ende.
                                usort($matches, static fn (array $a, array $b): int => [$b['from'], $a['to'], $a['id']] <=> [$a['from'], $b['to'], $b['id']]);
                                $resolved[$type] = $matches[0]['value'] ?? null;
                                if (count(array_unique(array_map(static fn (array $m): string => (string) $m['value'], $matches))) > 1) {
                                    ++$result['ambiguous'][$type];
                                }
                            }
                        }
                        unset($sweep);
                        $lastKey = $key;
                    }

                    $row = [$country, (string) $plz, (string) $ort];
                    foreach (array_keys(self::COLUMNS) as $type) {
                        $row[] = $resolved[$type];
                        if (null !== $resolved[$type]) {
                            ++$result['filled'][$type];
                        }
                    }
                    $row[] = $validTo?->format('Y-m-d');
                    $row[] = $takenAt;
                    $values[] = $row;
                    if ([] !== $resolved[self::TYPE_PRODUCTS]) {
                        $products[$plz."\0".$ort] = $resolved[self::TYPE_PRODUCTS];
                        ++$result['filled'][self::TYPE_PRODUCTS];
                    }

                    if (count($values) >= self::BATCH_SIZE) {
                        $this->insertRows($values);
                        $values = [];
                    }
                }
                $this->insertRows($values);
                $result['rows'] += count($places);

                $this->insertProducts($country, $products);
            }

            return $result;
        });
    }

    /**
     * Werte je Zustell-PLZ eines Landes wie bei der Übernahme – aus dem aktuellen Zonenbestand (null) oder einer
     * gesicherten Version. Grundlage für "geändert seit der letzten Version" (VersionChangeTracker): verglichen wird
     * je PLZ, nicht je Bereich – ein anders aufgeteilter Bereich mit gleichen Werten gilt nicht als Änderung.
     *
     * v: Wert (Laufzeit, Partner-ID; Produkte als sortierte Codes "A|B", leer = null);
     * z: Zonen-IDs, aus denen der Wert stammt (engster Bereich bzw. alle Bereiche bei Produkten).
     *
     * @return array<string, array<string, array{v: int|string|null, z: list<int>}>> PLZ => Zonentyp => Wert
     */
    public function resolveValues(string $country, ?\DateTimeImmutable $validTo): array
    {
        $plzs = array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT DISTINCT pst_plz FROM spst_postal_code WHERE pst_cntcode = ? AND pst_plz_art LIKE ?',
            [$country, self::DELIVERY_ART_PREFIX.'%'],
        ));
        usort($plzs, static fn (string $a, string $b): int => self::pad($a) <=> self::pad($b));

        $sweeps = [];
        foreach ([...array_keys(self::COLUMNS), self::TYPE_PRODUCTS] as $type) {
            $sweeps[$type] = ['zones' => $this->loadZones($type, $country, $validTo), 'next' => 0, 'active' => []];
        }

        $result = [];
        foreach ($plzs as $plz) {
            $key = self::pad($plz);
            foreach ($sweeps as $type => &$sweep) {
                $matches = $this->advance($sweep, $key);
                if (self::TYPE_PRODUCTS === $type) {
                    $codes = array_values(array_unique(array_merge([], ...array_column($matches, 'products'))));
                    sort($codes);
                    $result[$plz][$type] = ['v' => [] === $codes ? null : implode('|', $codes), 'z' => array_column(array_filter($matches, static fn (array $m): bool => [] !== $m['products']), 'id')];
                } else {
                    usort($matches, static fn (array $a, array $b): int => [$b['from'], $a['to'], $a['id']] <=> [$a['from'], $b['to'], $b['id']]);
                    $result[$plz][$type] = ['v' => $matches[0]['value'] ?? null, 'z' => isset($matches[0]) ? [$matches[0]['id']] : []];
                }
            }
            unset($sweep);
        }

        return $result;
    }

    /**
     * Zonen eines Typs, Landes und einer Version, sortiert nach Anfang.
     *
     * @return list<array{id: int, from: string, to: string, value: int|string|null, products: list<string>}>
     */
    private function loadZones(string $type, string $country, ?\DateTimeImmutable $validTo): array
    {
        $params = [$type, $country];
        if (null !== $validTo) {
            $params[] = $validTo->format('Y-m-d');
        }
        $versionSql = null === $validTo ? 'zon_valid_to IS NULL' : 'zon_valid_to = ?';

        $productsByZone = [];
        if (self::TYPE_PRODUCTS === $type) {
            foreach ($this->connection->iterateNumeric(
                'SELECT l.zzp_zonid, l.zzp_prdcode FROM szon_zone_product l JOIN szon_zone z ON z.zon_zonid = l.zzp_zonid
                 WHERE z.zon_ztyid = ? AND z.zon_cntcode = ? AND z.'.$versionSql,
                $params,
            ) as [$zoneId, $code]) {
                $productsByZone[(int) $zoneId][] = (string) $code;
            }
        }

        $zones = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT zon_zonid, zon_zip_from, zon_zip_to, zon_value, zon_relid FROM szon_zone
             WHERE zon_ztyid = ? AND zon_cntcode = ? AND '.$versionSql.' AND zon_zip_from IS NOT NULL',
            $params,
        ) as $zone) {
            $from = self::pad(trim((string) $zone['zon_zip_from']));
            $to = null === $zone['zon_zip_to'] || '' === trim((string) $zone['zon_zip_to']) ? $from : self::pad(trim((string) $zone['zon_zip_to']));
            $value = match ($type) {
                self::TYPE_DELIVERY_PARTNER, self::TYPE_PICKUP_PARTNER => null === $zone['zon_relid'] ? null : (int) $zone['zon_relid'],
                self::TYPE_DELIVERY_HOURS, self::TYPE_PICKUP_HOURS => ctype_digit(trim((string) $zone['zon_value'])) ? (int) trim((string) $zone['zon_value']) : null,
                default => null,
            };
            $zones[] = ['id' => (int) $zone['zon_zonid'], 'from' => $from, 'to' => $to, 'value' => $value, 'products' => $productsByZone[(int) $zone['zon_zonid']] ?? []];
        }
        usort($zones, static fn (array $a, array $b): int => [$a['from'], $a['id']] <=> [$b['from'], $b['id']]);

        return $zones;
    }

    /**
     * Bereiche, in denen die PLZ liegt (PLZ werden aufsteigend abgefragt).
     *
     * @param array{zones: list<array<string, mixed>>, next: int, active: list<array<string, mixed>>} $sweep
     *
     * @return list<array<string, mixed>>
     */
    private function advance(array &$sweep, string $key): array
    {
        while ($sweep['next'] < count($sweep['zones']) && $sweep['zones'][$sweep['next']]['from'] <= $key) {
            $sweep['active'][] = $sweep['zones'][$sweep['next']];
            ++$sweep['next'];
        }
        $sweep['active'] = array_values(array_filter($sweep['active'], static fn (array $zone): bool => $zone['to'] >= $key));

        return $sweep['active'];
    }

    /**
     * @param list<list<mixed>> $rows
     */
    private function insertRows(array $rows): void
    {
        if ([] === $rows) {
            return;
        }
        $this->connection->executeStatement(
            'INSERT INTO spzo_postal_zone (pzo_cntcode, pzo_plz, pzo_ort, pzo_delivery_hours, pzo_pickup_hours, pzo_delivery_relid, pzo_pickup_relid, pzo_source_valid_to, pzo_taken_at) VALUES '
            .implode(', ', array_fill(0, count($rows), '(?, ?, ?, ?, ?, ?, ?, ?, ?)')),
            array_merge(...$rows),
        );
    }

    /**
     * @param array<string, list<string>> $products "PLZ\0Ort" => Produktcodes
     */
    private function insertProducts(string $country, array $products): void
    {
        if ([] === $products) {
            return;
        }
        $links = [];
        foreach ($this->connection->iterateNumeric('SELECT pzo_id, pzo_plz, pzo_ort FROM spzo_postal_zone WHERE pzo_cntcode = ?', [$country]) as [$id, $plz, $ort]) {
            foreach ($products[$plz."\0".$ort] ?? [] as $code) {
                $links[] = [(int) $id, $code];
            }
        }
        foreach (array_chunk($links, self::BATCH_SIZE) as $chunk) {
            $this->connection->executeStatement(
                'INSERT INTO spzo_postal_zone_product (pzp_pzoid, pzp_prdcode) VALUES '.implode(', ', array_fill(0, count($chunk), '(?, ?)')),
                array_merge(...$chunk),
            );
        }
    }

    /** PLZ für den Vergleich auf gleiche Länge bringen ("1000" < "10000"), wie im Download osl_gebiete. */
    private static function pad(string $zip): string
    {
        return str_pad($zip, 10, '0', STR_PAD_LEFT);
    }
}

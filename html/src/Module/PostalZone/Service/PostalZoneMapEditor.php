<?php

namespace App\Module\PostalZone\Service;

use App\Module\PostalArea\Controller\PostalAreaMapController;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * Kartenbearbeitung der PLZ-Zuordnung (Deutschland): Werte je PLZ lesen und für mehrere PLZ auf einmal ändern.
 *
 * Eine PLZ kann mehrere Orte (Zeilen) haben. Gelesen wird je PLZ der gemeinsame Wert; haben die Orte verschiedene
 * Werte, ist das Feld "gemischt". Geändert werden immer alle Orte der PLZ. Jede Änderung liefert den vorherigen
 * Stand der Zeilen zurück (Rückgängig stellt ihn exakt wieder her, auch "von Hand geändert").
 */
final class PostalZoneMapEditor
{
    public const COUNTRY = 'DE';

    /** Feld der Karte => Spalte in spzo_postal_zone. */
    private const COLUMNS = [
        'deliveryPartner' => 'pzo_delivery_relid',
        'pickupPartner' => 'pzo_pickup_relid',
        'deliveryHours' => 'pzo_delivery_hours',
        'pickupHours' => 'pzo_pickup_hours',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly PostalZoneDistance $distance,
    ) {
    }

    /**
     * Alles, was die Karte braucht: Werte je PLZ, Partner (mit Farbe wie auf der Karte-DE) und Produkte.
     *
     * @return array{postalCodes: array<string, array<string, mixed>>, partners: list<array<string, mixed>>, products: list<array<string, mixed>>, rows: int}
     */
    public function data(): array
    {
        $rows = $this->fetchRows(null);

        return [
            'postalCodes' => self::aggregate($rows),
            'partners' => $this->partners(),
            'products' => array_map(static fn (array $row): array => [
                'code' => (string) $row['prd_code'],
                'name' => (string) ($row['prd_name'] ?? ''),
                'active' => (bool) $row['prd_active'],
            ], $this->connection->fetchAllAssociative('SELECT prd_code, prd_name, prd_active FROM sprd_product WHERE prd_active = 1 ORDER BY prd_sort, prd_code')),
            'rows' => count($rows),
        ];
    }

    /**
     * Ändert die angegebenen Felder für alle Orte der PLZ. Nicht angegebene Felder bleiben, wie sie sind.
     *
     * @param list<string>         $postalCodes
     * @param array<string, mixed> $changes     deliveryPartner/pickupPartner (Partner-ID oder null), deliveryHours/pickupHours
     *                                          (Stunden oder null), products: {add: list<string>, remove: list<string>}
     *
     * @return array{rows: int, undo: list<array<string, mixed>>, postalCodes: array<string, array<string, mixed>>}
     */
    public function apply(array $postalCodes, array $changes): array
    {
        $postalCodes = $this->validPostalCodes($postalCodes);
        [$set, $add, $remove] = $this->validChanges($changes);
        if ([] === $set && [] === $add && [] === $remove) {
            throw new \DomainException('Es wurde kein Wert geändert.');
        }

        $before = $this->fetchRows($postalCodes);
        if ([] === $before) {
            throw new \DomainException('Zu den gewählten PLZ gibt es keine Zeilen in der PLZ-Zuordnung.');
        }
        $ids = array_map(static fn (array $row): int => (int) $row['pzo_id'], $before);

        $this->connection->transactional(function () use ($ids, $set, $add, $remove): void {
            foreach (array_chunk($ids, 1000) as $chunk) {
                $assignments = ['pzo_edited_at = ?'];
                $params = [(new \DateTimeImmutable())->format('Y-m-d H:i:s')];
                foreach ($set as $column => $value) {
                    $assignments[] = $column.' = ?';
                    $params[] = $value;
                }
                $this->connection->executeStatement(
                    'UPDATE spzo_postal_zone SET '.implode(', ', $assignments).' WHERE pzo_id IN (?)',
                    [...$params, $chunk],
                    [...array_fill(0, count($params), null), ArrayParameterType::INTEGER],
                );
                if ([] !== $remove) {
                    $this->connection->executeStatement(
                        'DELETE FROM spzo_postal_zone_product WHERE pzp_pzoid IN (?) AND pzp_prdcode IN (?)',
                        [$chunk, $remove],
                        [ArrayParameterType::INTEGER, ArrayParameterType::STRING],
                    );
                }
                $this->insertProducts($chunk, $add);
            }
        });
        if (array_key_exists('pzo_delivery_relid', $set)) {
            // Anderer zustellender Partner: Entfernung aus dem Zwischenspeicher (oder leer bis zur nächsten Abfrage).
            $this->distance->applyCached(self::COUNTRY);
        }

        return [
            'rows' => count($ids),
            'undo' => array_map(self::snapshot(...), $before),
            'postalCodes' => self::aggregate($this->fetchRows($postalCodes)),
        ];
    }

    /**
     * Rückgängig: stellt Zeilen exakt auf einen früheren Stand (aus apply()) zurück.
     *
     * @param list<array<string, mixed>> $snapshot
     *
     * @return array{rows: int, undo: list<array<string, mixed>>, postalCodes: array<string, array<string, mixed>>}
     */
    public function restore(array $snapshot): array
    {
        $partnerIds = array_flip(array_map('intval', $this->connection->fetchFirstColumn('SELECT rel_id FROM srel_partner')));
        $productCodes = array_flip(array_map('strval', $this->connection->fetchFirstColumn('SELECT prd_code FROM sprd_product')));
        $rows = [];
        foreach ($snapshot as $entry) {
            $id = (int) ($entry['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }
            $partner = static fn (mixed $value): ?int => null === $value || !isset($partnerIds[(int) $value]) ? null : (int) $value;
            $hours = static fn (mixed $value): ?int => is_numeric($value) && (int) $value >= 0 && (int) $value <= 9999 ? (int) $value : null;
            $edited = is_string($entry['editedAt'] ?? null) && false !== \DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $entry['editedAt']) ? $entry['editedAt'] : null;
            $rows[$id] = [
                'pzo_delivery_relid' => $partner($entry['deliveryPartner'] ?? null),
                'pzo_pickup_relid' => $partner($entry['pickupPartner'] ?? null),
                'pzo_delivery_hours' => $hours($entry['deliveryHours'] ?? null),
                'pzo_pickup_hours' => $hours($entry['pickupHours'] ?? null),
                'pzo_edited_at' => $edited,
                'products' => array_values(array_filter(array_map('strval', (array) ($entry['products'] ?? [])), static fn (string $code): bool => isset($productCodes[$code]))),
            ];
        }
        if ([] === $rows) {
            throw new \DomainException('Es gibt nichts rückgängig zu machen.');
        }

        // Nur Zeilen, die es (in Deutschland) noch gibt.
        $existing = $this->connection->fetchAllAssociative(
            'SELECT pzo_id, pzo_plz FROM spzo_postal_zone WHERE pzo_cntcode = ? AND pzo_id IN (?)',
            [self::COUNTRY, array_keys($rows)],
            [null, ArrayParameterType::INTEGER],
        );
        if ([] === $existing) {
            throw new \DomainException('Die Zeilen gibt es nicht mehr (PLZ-Zuordnung inzwischen neu geholt?).');
        }
        $postalCodes = array_values(array_unique(array_map(static fn (array $row): string => (string) $row['pzo_plz'], $existing)));
        $before = $this->fetchRows($postalCodes);

        $this->connection->transactional(function () use ($existing, $rows): void {
            foreach ($existing as $row) {
                $id = (int) $row['pzo_id'];
                $values = $rows[$id];
                $products = $values['products'];
                unset($values['products']);
                $this->connection->update('spzo_postal_zone', $values, ['pzo_id' => $id]);
                $this->connection->executeStatement('DELETE FROM spzo_postal_zone_product WHERE pzp_pzoid = ?', [$id]);
                $this->insertProducts([$id], $products);
            }
        });
        $this->distance->applyCached(self::COUNTRY);

        return [
            'rows' => count($existing),
            // Wiederholen: der Stand vor dem Rückgängigmachen.
            'undo' => array_map(self::snapshot(...), array_values(array_filter($before, static fn (array $row): bool => isset($rows[(int) $row['pzo_id']])))),
            'postalCodes' => self::aggregate($this->fetchRows($postalCodes)),
        ];
    }

    /**
     * @param list<int>    $ids
     * @param list<string> $codes
     */
    private function insertProducts(array $ids, array $codes): void
    {
        if ([] === $ids || [] === $codes) {
            return;
        }
        $values = [];
        $params = [];
        foreach ($ids as $id) {
            foreach ($codes as $code) {
                $values[] = '(?, ?)';
                array_push($params, $id, $code);
            }
        }
        $this->connection->executeStatement('INSERT IGNORE INTO spzo_postal_zone_product (pzp_pzoid, pzp_prdcode) VALUES '.implode(', ', $values), $params);
    }

    /**
     * Zeilen der PLZ-Zuordnung (Deutschland) mit Produktausschluss; null = alle.
     *
     * @param list<string>|null $postalCodes
     *
     * @return list<array<string, mixed>>
     */
    private function fetchRows(?array $postalCodes): array
    {
        $sql = 'SELECT z.pzo_id, z.pzo_plz, z.pzo_ort, z.pzo_delivery_relid, z.pzo_pickup_relid, z.pzo_delivery_hours, z.pzo_pickup_hours,
                       z.pzo_edited_at, z.pzo_distance_km,
                       (SELECT GROUP_CONCAT(zp.pzp_prdcode ORDER BY p.prd_sort, p.prd_code SEPARATOR \'|\')
                        FROM spzo_postal_zone_product zp JOIN sprd_product p ON p.prd_code = zp.pzp_prdcode WHERE zp.pzp_pzoid = z.pzo_id) AS products
                FROM spzo_postal_zone z WHERE z.pzo_cntcode = ?';
        if (null === $postalCodes) {
            return $this->connection->fetchAllAssociative($sql.' ORDER BY z.pzo_plz, z.pzo_ort', [self::COUNTRY]);
        }
        $rows = [];
        foreach (array_chunk($postalCodes, 1000) as $chunk) {
            array_push($rows, ...$this->connection->fetchAllAssociative(
                $sql.' AND z.pzo_plz IN (?) ORDER BY z.pzo_plz, z.pzo_ort',
                [self::COUNTRY, $chunk],
                [null, ArrayParameterType::STRING],
            ));
        }

        return $rows;
    }

    /**
     * Werte je PLZ: d/p = Partner-ID Zustellung/Abholung, dh/ph = Laufzeit Zustellung/Abholung, pr = Produkte ("A|B"),
     * o = Orte, e = von Hand geändert, km = Entfernung, m = Felder mit unterschiedlichen Werten je Ort.
     *
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, array<string, mixed>>
     */
    private static function aggregate(array $rows): array
    {
        $fields = ['d' => 'pzo_delivery_relid', 'p' => 'pzo_pickup_relid', 'dh' => 'pzo_delivery_hours', 'ph' => 'pzo_pickup_hours', 'pr' => 'products'];
        $result = [];
        foreach ($rows as $row) {
            $plz = (string) $row['pzo_plz'];
            $values = [];
            foreach ($fields as $key => $column) {
                $value = $row[$column];
                $values[$key] = 'pr' === $key ? (string) ($value ?? '') : (null === $value ? null : (int) $value);
            }
            if (!isset($result[$plz])) {
                $result[$plz] = $values + ['o' => [], 'e' => false, 'km' => null, 'm' => []];
            } else {
                foreach ($fields as $key => $column) {
                    if ($result[$plz][$key] !== $values[$key] && !in_array($key, $result[$plz]['m'], true)) {
                        $result[$plz]['m'][] = $key;
                    }
                }
            }
            $result[$plz]['o'][] = (string) $row['pzo_ort'];
            $result[$plz]['e'] = $result[$plz]['e'] || null !== $row['pzo_edited_at'];
            $result[$plz]['km'] ??= null === $row['pzo_distance_km'] ? null : (int) $row['pzo_distance_km'];
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private static function snapshot(array $row): array
    {
        return [
            'id' => (int) $row['pzo_id'],
            'deliveryPartner' => null === $row['pzo_delivery_relid'] ? null : (int) $row['pzo_delivery_relid'],
            'pickupPartner' => null === $row['pzo_pickup_relid'] ? null : (int) $row['pzo_pickup_relid'],
            'deliveryHours' => null === $row['pzo_delivery_hours'] ? null : (int) $row['pzo_delivery_hours'],
            'pickupHours' => null === $row['pzo_pickup_hours'] ? null : (int) $row['pzo_pickup_hours'],
            'products' => '' === (string) ($row['products'] ?? '') ? [] : explode('|', (string) $row['products']),
            'editedAt' => null === $row['pzo_edited_at'] ? null : (string) $row['pzo_edited_at'],
        ];
    }

    /**
     * Partner mit Farbe in derselben Reihenfolge wie die Karte-DE (aktueller Stand), dazu Partner-Produktausschlüsse.
     *
     * @return list<array<string, mixed>>
     */
    private function partners(): array
    {
        $excluded = [];
        foreach ($this->connection->fetchAllAssociative('SELECT rpp_relid, rpp_prdcode FROM srel_partner_product') as $row) {
            $excluded[(int) $row['rpp_relid']][] = (string) $row['rpp_prdcode'];
        }
        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.rel_id, p.rel_relid, p.rel_bez, p.rel_name, p.rel_active
             FROM (SELECT rel_id FROM srel_partner UNION SELECT DISTINCT pve_rel_id FROM srel_partner_version) x
             LEFT JOIN srel_partner p ON p.rel_id = x.rel_id
             ORDER BY COALESCE(p.rel_relid, (SELECT MIN(pve_relid) FROM srel_partner_version WHERE pve_rel_id = x.rel_id)), x.rel_id'
        );
        $partners = [];
        foreach ($rows as $index => $row) {
            if (null === $row['rel_relid']) {
                continue; // nur noch in Versionen vorhanden
            }
            $id = (int) $row['rel_id'];
            $partners[] = [
                'id' => $id,
                'relId' => (int) $row['rel_relid'],
                'code' => (string) ($row['rel_bez'] ?? ''),
                'name' => (string) $row['rel_name'],
                'active' => (bool) $row['rel_active'],
                'color' => PostalAreaMapController::color($index),
                'excluded' => $excluded[$id] ?? [],
            ];
        }

        return $partners;
    }

    /**
     * @param list<mixed> $postalCodes
     *
     * @return list<string>
     */
    private function validPostalCodes(array $postalCodes): array
    {
        $valid = array_values(array_unique(array_filter(array_map('strval', $postalCodes), static fn (string $plz): bool => 1 === preg_match('/^\d{5}$/', $plz))));
        if ([] === $valid) {
            throw new \DomainException('Es ist keine PLZ ausgewählt.');
        }

        return $valid;
    }

    /**
     * @param array<string, mixed> $changes
     *
     * @return array{0: array<string, int|null>, 1: list<string>, 2: list<string>}
     */
    private function validChanges(array $changes): array
    {
        $set = [];
        foreach (['deliveryPartner', 'pickupPartner'] as $key) {
            if (!array_key_exists($key, $changes)) {
                continue;
            }
            $value = $changes[$key];
            if (null !== $value && false === $this->connection->fetchOne('SELECT 1 FROM srel_partner WHERE rel_id = ?', [(int) $value])) {
                throw new \DomainException('Den gewählten Systempartner gibt es nicht.');
            }
            $set[self::COLUMNS[$key]] = null === $value ? null : (int) $value;
        }
        foreach (['deliveryHours' => 'Laufzeit Zustellung', 'pickupHours' => 'Laufzeit Abholung'] as $key => $label) {
            if (!array_key_exists($key, $changes)) {
                continue;
            }
            $value = $changes[$key];
            if (null !== $value && (1 !== preg_match('/^\d{1,4}$/', (string) $value))) {
                throw new \DomainException($label.': bitte eine ganze Zahl in Stunden eingeben, z. B. 24.');
            }
            $set[self::COLUMNS[$key]] = null === $value ? null : (int) $value;
        }

        $known = array_map('strval', $this->connection->fetchFirstColumn('SELECT prd_code FROM sprd_product'));
        $codes = static fn (mixed $list): array => array_values(array_unique(array_map('strval', is_array($list) ? $list : [])));
        $add = $codes($changes['products']['add'] ?? []);
        $remove = $codes($changes['products']['remove'] ?? []);
        if ([] !== $unknown = array_diff([...$add, ...$remove], $known)) {
            throw new \DomainException(sprintf('Produktausschluss: „%s“ gibt es nicht.', implode('“, „', $unknown)));
        }

        return [$set, $add, array_values(array_diff($remove, $add))];
    }
}

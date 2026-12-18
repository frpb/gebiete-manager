<?php

namespace App\Module\Zone\Service;

use App\Module\PostalZone\Service\PostalZoneTakeover;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Änderungen seit der zuletzt angelegten Version: vergleicht den aktuellen Stand (gültig bis leer) mit dieser Version.
 * Sobald eine neue Version angelegt ist, gleichen sich beide und die Kennzeichnung verschwindet.
 *
 * Bereiche:
 *   - zones: je Zustell-PLZ (siehe zoneChanges), Länder ohne Postleitzahlen wie die folgenden.
 *   - surcharges / internationalZones: Zeilenvergleich mit den Kopien der Version. Unveränderte Zeilen werden
 *     paarweise zugeordnet; übrig bleibende Zeilen mit gleichem Schlüssel (z. B. gleicher PLZ-Bereich) gelten als
 *     "geändert" (mit altem Wert), sonst als "neu" bzw. "gelöscht".
 *   - partners: aktuelle Stammdaten gegen die eingefrorene Kopie (srel_partner_version), mit den geänderten Feldern.
 *   - hubs / products: ebenso gegen shub_hub_version bzw. sprd_product_version (Schlüssel: Kürzel).
 *   - postalZones: nicht versioniert – jede Zeile gegen die Werte, die die Zonen der Version für ihre PLZ ergeben.
 *
 * Grundlage ist die zuletzt angelegte Version (szon_version_info), ohne Zeitpunkt die mit dem spätesten Datum.
 * Ergebnisse werden je Anfrage zwischengespeichert (Menü und Liste brauchen dieselben Daten), die Vergleiche je PLZ
 * zusätzlich im App-Cache mit einem Fingerabdruck der Daten.
 */
final class VersionChangeTracker implements ResetInterface
{
    public const AREAS = ['zones', 'postalZones', 'internationalZones', 'surcharges', 'partners', 'hubs', 'products'];

    /** Hubs (shub_hub_version) und Produkte (sprd_product_version): Feld => Bezeichnung im Hinweis. */
    private const HUB_FIELDS = ['name' => 'Name', 'sort' => 'Reihenfolge', 'lat' => 'Standort', 'lng' => 'Standort'];
    private const PRODUCT_FIELDS = ['name' => 'Bezeichnung', 'sort' => 'Reihenfolge', 'active' => 'Aktiv'];

    private const PARTNER_FIELDS = [
        'relid' => 'Relid', 'bez' => 'Kürzel', 'name' => 'Name', 'ustid' => 'USt-ID', 'fon' => 'Telefon', 'active' => 'Aktiv',
        'lat' => 'Standort', 'lng' => 'Standort',
        'billing_name' => 'Rechnungsadresse', 'billing_street' => 'Rechnungsadresse', 'billing_postcode' => 'Rechnungsadresse',
        'billing_location' => 'Rechnungsadresse', 'billing_cntcode' => 'Rechnungsadresse',
        'delivery_name' => 'Lieferadresse', 'delivery_street' => 'Lieferadresse', 'delivery_postcode' => 'Lieferadresse',
        'delivery_location' => 'Lieferadresse', 'delivery_cntcode' => 'Lieferadresse',
        'hubs' => 'Hubs', 'excluded_products' => 'Produktausschluss',
    ];

    /** @var array{validTo: \DateTimeImmutable, createdAt: ?\DateTimeImmutable}|false|null */
    private array|false|null $baseline = null;

    /** @var array<string, array<string, mixed>> */
    private array $cache = [];

    /** @var array<int, string>|null */
    private ?array $partnerShortNames = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly PostalZoneTakeover $takeover,
        private readonly CacheInterface $appCache,
    ) {
    }

    /** Zwischenspeicher nur je Anfrage (kernel.reset, z. B. für langlaufende Worker). */
    public function reset(): void
    {
        $this->baseline = null;
        $this->cache = [];
        $this->partnerShortNames = null;
    }

    /**
     * Zuletzt angelegte Version, mit der verglichen wird; null = es gibt noch keine Version.
     *
     * @return array{validTo: \DateTimeImmutable, createdAt: ?\DateTimeImmutable}|null
     */
    public function baseline(): ?array
    {
        if (null === $this->baseline) {
            $this->baseline = false;
            try {
                $row = $this->connection->fetchAssociative(
                    'SELECT v.valid_to, i.vin_created_at AS created_at
                     FROM (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v
                     LEFT JOIN szon_version_info i ON i.vin_valid_to = v.valid_to
                     ORDER BY i.vin_created_at IS NULL, i.vin_created_at DESC, v.valid_to DESC LIMIT 1'
                );
            } catch (\Throwable) {
                // Tabelle szon_version_info fehlt noch (Migration nicht gelaufen): nach dem spätesten Datum.
                $validTo = $this->connection->fetchOne('SELECT MAX(zon_valid_to) FROM szon_zone');
                $row = false === $validTo || null === $validTo ? false : ['valid_to' => $validTo, 'created_at' => null];
            }
            if (false !== $row) {
                $this->baseline = [
                    'validTo' => new \DateTimeImmutable((string) $row['valid_to']),
                    'createdAt' => null === $row['created_at'] ? null : new \DateTimeImmutable((string) $row['created_at']),
                ];
            }
        }

        return false === $this->baseline ? null : $this->baseline;
    }

    /**
     * Anzahl der Änderungen je Bereich (geändert + neu + gelöscht), nur Bereiche mit Änderungen.
     *
     * @return array<string, int>
     */
    public function counts(): array
    {
        $counts = [];
        foreach (self::AREAS as $area) {
            $changes = $this->changes($area);
            if (null !== $changes && $changes['count'] > 0) {
                $counts[$area] = $changes['count'];
            }
        }

        return $counts;
    }

    /**
     * Änderungen eines Bereichs; null = keine Version zum Vergleichen.
     *
     * rows:    Zeilen-ID => {state: 'new'|'changed', title: Hinweistext, scope: Gruppierung (z. B. Zonentyp|Land)}
     * deleted: in der Version vorhanden, im aktuellen Stand nicht mehr – {label, scope}
     *
     * @return array{baseline: \DateTimeImmutable, rows: array<int, array{state: string, title: string, scope: string}>, deleted: list<array{label: string, scope: string}>, count: int, since: ?\DateTimeImmutable}|null
     */
    public function changes(string $area): ?array
    {
        $baseline = $this->baseline();
        if (null === $baseline) {
            return null;
        }

        return $this->cache[$area] ??= match ($area) {
            'zones' => $this->cached('zones', $baseline['validTo'], $baseline['createdAt'], fn (): array => $this->zoneChanges($baseline['validTo'])),
            'surcharges' => $this->surchargeChanges($baseline['validTo']),
            'internationalZones' => $this->internationalZoneChanges($baseline['validTo']),
            'partners' => $this->partnerChanges($baseline['validTo']),
            'hubs' => $this->masterDataChanges(
                $baseline['validTo'],
                'SELECT hub_code AS id, hub_name AS name, hub_sort AS sort, hub_lat AS lat, hub_lng AS lng FROM shub_hub',
                'SELECT hve_code AS id, hve_name AS name, hve_sort AS sort, hve_lat AS lat, hve_lng AS lng FROM shub_hub_version WHERE hve_valid_to = ?',
                self::HUB_FIELDS,
            ),
            'products' => $this->masterDataChanges(
                $baseline['validTo'],
                'SELECT prd_code AS id, prd_name AS name, prd_sort AS sort, prd_active AS active FROM sprd_product',
                'SELECT ppv_prdcode AS id, ppv_name AS name, ppv_sort AS sort, ppv_active AS active FROM sprd_product_version WHERE ppv_valid_to = ?',
                self::PRODUCT_FIELDS,
            ),
            'postalZones' => $this->cached('postalZones', $baseline['validTo'], $baseline['createdAt'], fn (): array => $this->postalZoneChanges($baseline['validTo'])),
            default => throw new \InvalidArgumentException(sprintf('Unbekannter Bereich "%s".', $area)),
        };
    }

    /**
     * PLZ-Bereiche. Länder mit Postleitzahlen werden je Zustell-PLZ verglichen (Werte wie bei der Übernahme in die
     * PLZ-Zuordnung): markiert wird der Bereich, aus dem eine PLZ jetzt einen anderen Wert bekommt; ein nur anders
     * aufgeteilter Bereich (z. B. nach "Daten schreiben") gilt nicht als Änderung. Länder ohne Postleitzahlen: Zeilenvergleich.
     */
    private function zoneChanges(\DateTimeImmutable $validTo): array
    {
        $sql = 'SELECT z.zon_zonid AS id, z.zon_ztyid AS type, z.zon_cntcode AS country, z.zon_zip_from AS zip_from, z.zon_zip_to AS zip_to,
                       z.zon_valid_from AS valid_from, z.zon_value AS value, p.rel_bez AS partner,
                       (SELECT GROUP_CONCAT(zzp_prdcode ORDER BY zzp_prdcode SEPARATOR \'|\') FROM szon_zone_product WHERE zzp_zonid = z.zon_zonid) AS products
                FROM szon_zone z LEFT JOIN srel_partner p ON p.rel_id = z.zon_relid WHERE ';
        $current = $this->connection->fetchAllAssociative($sql.'z.zon_valid_to IS NULL');
        $previous = $this->connection->fetchAllAssociative($sql.'z.zon_valid_to = ?', [$validTo->format('Y-m-d')]);

        $value = static fn (array $row): string => implode(' ', array_filter([
            $row['value'], $row['partner'], $row['products'],
        ], static fn ($part): bool => null !== $part && '' !== $part)) ?: '–';
        $label = static fn (array $row): string => sprintf('%s ab %s: %s', self::range($row['zip_from'], $row['zip_to']), (new \DateTimeImmutable($row['valid_from']))->format('d.m.Y'), $value($row));
        $scope = static fn (array $row): string => $row['type'].'|'.$row['country'];

        $plzCountries = $this->takeover->availableCountries();
        $isPerPlz = static fn (array $row): bool => in_array($row['country'], $plzCountries, true);

        // Länder ohne Postleitzahlen: Zeilenvergleich.
        $result = $this->compare(
            $validTo,
            array_values(array_filter($current, static fn (array $row): bool => !$isPerPlz($row))),
            array_values(array_filter($previous, static fn (array $row): bool => !$isPerPlz($row))),
            key: static fn (array $row): string => implode('|', [$row['type'], $row['country'], $row['zip_from'], $row['zip_to']]),
            signature: static fn (array $row): string => implode('|', [$row['type'], $row['country'], $row['zip_from'], $row['zip_to'], $row['valid_from'], $row['value'], $row['partner'], $row['products']]),
            scope: $scope,
            label: $label,
            before: static fn (array $row): string => $value($row).' (ab '.(new \DateTimeImmutable($row['valid_from']))->format('d.m.Y').')',
        );

        // Länder mit Postleitzahlen: je PLZ.
        $previousById = array_column($previous, null, 'id');
        $currentById = array_column($current, null, 'id');
        $since = 'seit Version gültig ab '.$validTo->format('d.m.Y');
        $marks = [];
        $deleted = [];
        foreach (array_intersect($plzCountries, array_unique(array_merge(array_column($current, 'country'), array_column($previous, 'country')))) as $country) {
            $now = $this->takeover->resolveValues($country, null);
            $old = $this->takeover->resolveValues($country, $validTo);
            foreach ($now as $plz => $types) {
                foreach ($types as $type => $resolved) {
                    $before = $old[$plz][$type] ?? ['v' => null, 'z' => []];
                    if ($resolved['v'] === $before['v']) {
                        continue;
                    }
                    $text = sprintf('%s: %s → %s', $plz, $this->formatZoneValue($type, $before['v']), $this->formatZoneValue($type, $resolved['v']));
                    foreach ($resolved['z'] as $id) {
                        $marks[$id]['count'] = ($marks[$id]['count'] ?? 0) + 1;
                        $marks[$id]['example'] ??= $text;
                    }
                    // Kein Bereich mehr für die PLZ: die alten Bereiche als gelöscht aufführen.
                    if ([] === $resolved['z']) {
                        foreach ($before['z'] as $id) {
                            if (isset($previousById[$id])) {
                                $deleted[$id] = ['label' => $label($previousById[$id]), 'scope' => $scope($previousById[$id])];
                            }
                        }
                    }
                }
            }
        }
        foreach ($marks as $id => $mark) {
            if (isset($currentById[$id])) {
                $result['rows'][$id] = [
                    'state' => 'changed',
                    'title' => sprintf('Geändert %s: %d PLZ mit anderem Wert, z. B. %s', $since, $mark['count'], $mark['example']),
                    'scope' => $scope($currentById[$id]),
                ];
            }
        }
        $result['deleted'] = [...$result['deleted'], ...array_values($deleted)];

        return $this->result($validTo, $result['rows'], $result['deleted']);
    }

    private function formatZoneValue(string $type, int|string|null $value): string
    {
        if (null === $value) {
            return '–';
        }

        return match ($type) {
            PostalZoneTakeover::TYPE_DELIVERY_PARTNER, PostalZoneTakeover::TYPE_PICKUP_PARTNER => $this->partnerShortNames()[(int) $value] ?? '#'.$value,
            PostalZoneTakeover::TYPE_DELIVERY_HOURS, PostalZoneTakeover::TYPE_PICKUP_HOURS => $value.' Std.',
            default => (string) $value,
        };
    }

    /** @return array<int, string> */
    private function partnerShortNames(): array
    {
        return $this->partnerShortNames ??= array_map('strval', $this->connection->fetchAllKeyValue('SELECT rel_id, COALESCE(rel_bez, rel_name) FROM srel_partner'));
    }

    /**
     * Fingerabdruck der Daten eines Bereichs: ändert sich bei jeder Änderung – Schlüssel für den Zwischenspeicher.
     */
    private function fingerprint(string $area): string
    {
        $queries = match ($area) {
            'zones' => [
                "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|', zon_zonid, zon_ztyid, zon_cntcode, zon_zip_from, zon_zip_to, zon_valid_from, zon_value, zon_relid, zon_valid_to))), 0) FROM szon_zone",
                "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT(zzp_zonid, '|', zzp_prdcode))), 0) FROM szon_zone_product",
                "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|', rel_id, rel_bez, rel_name))), 0) FROM srel_partner",
                'SELECT COUNT(*) FROM spst_postal_code',
            ],
            'postalZones' => [
                "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|', pzo_id, pzo_plz, pzo_ort, pzo_delivery_hours, pzo_pickup_hours, pzo_delivery_relid, pzo_pickup_relid))), 0) FROM spzo_postal_zone",
                "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT(pzp_pzoid, '|', pzp_prdcode))), 0) FROM spzo_postal_zone_product",
                "SELECT COUNT(*), COALESCE(SUM(CRC32(CONCAT_WS('|', rel_id, rel_bez, rel_name))), 0) FROM srel_partner",
                'SELECT COUNT(*) FROM spst_postal_code',
            ],
        };
        $parts = [];
        foreach ($queries as $query) {
            $parts[] = implode(',', $this->connection->fetchNumeric($query) ?: []);
        }

        return implode(';', $parts);
    }

    /**
     * Aufwendige Vergleiche (je PLZ) über Anfragen hinweg zwischenspeichern, solange sich weder die Daten noch die
     * Vergleichsversion ändern.
     */
    private function cached(string $area, \DateTimeImmutable $validTo, ?\DateTimeImmutable $createdAt, \Closure $compute): array
    {
        $key = 'version_changes_'.$area.'_'.md5($validTo->format('Y-m-d').'|'.$createdAt?->format('c').'|'.$this->fingerprint($area));

        return $this->appCache->get($key, static function (ItemInterface $item) use ($compute): array {
            $item->expiresAfter(86400);

            return $compute();
        });
    }

    private function surchargeChanges(\DateTimeImmutable $validTo): array
    {
        // Partner-Aufschläge (sur_relid, ohne Land): Partner über sein Kürzel (sonst Name) kenntlich machen.
        $sql = 'SELECT sur_id AS id, sur_cntcode AS country, sur_relid AS relid, COALESCE(NULLIF(p.rel_bez, \'\'), p.rel_name) AS partner,
                       sur_plz AS plz, sur_plz_to AS plz_to, sur_type AS type, sur_value AS value, sur_label AS label
                FROM ssur_surcharge LEFT JOIN srel_partner p ON p.rel_id = sur_relid WHERE ';
        $current = $this->connection->fetchAllAssociative($sql.'sur_valid_to IS NULL');
        $previous = $this->connection->fetchAllAssociative($sql.'sur_valid_to = ?', [$validTo->format('Y-m-d')]);

        $value = static fn (array $row): string => number_format((float) $row['value'], 2, ',', '.').' '.('Prozent' === $row['type'] ? '%' : $row['type']);

        return $this->compare(
            $validTo,
            $current,
            $previous,
            key: static fn (array $row): string => implode('|', [$row['country'], $row['relid'], $row['plz'], $row['plz_to'], $row['label']]),
            signature: static fn (array $row): string => implode('|', [$row['country'], $row['relid'], $row['plz'], $row['plz_to'], $row['label'], $row['type'], $row['value']]),
            scope: static fn (array $row): string => (string) $row['country'],
            label: static fn (array $row): string => null !== $row['relid']
                ? sprintf('Partner %s %s: %s', $row['partner'], $row['label'], $value($row))
                : sprintf('%s %s %s: %s', $row['country'], null === $row['plz'] ? 'ganzes Land' : self::range($row['plz'], $row['plz_to']), $row['label'], $value($row)),
            before: $value,
        );
    }

    private function internationalZoneChanges(\DateTimeImmutable $validTo): array
    {
        $sql = 'SELECT izo_id AS id, izo_cntcode AS country, izo_zip_from AS zip_from, izo_zip_to AS zip_to, izo_zone AS zone
                FROM sizo_international_zone WHERE ';
        $current = $this->connection->fetchAllAssociative($sql.'izo_valid_to IS NULL');
        $previous = $this->connection->fetchAllAssociative($sql.'izo_valid_to = ?', [$validTo->format('Y-m-d')]);

        return $this->compare(
            $validTo,
            $current,
            $previous,
            key: static fn (array $row): string => implode('|', [$row['country'], $row['zip_from'], $row['zip_to']]),
            signature: static fn (array $row): string => implode('|', [$row['country'], $row['zip_from'], $row['zip_to'], $row['zone']]),
            scope: static fn (array $row): string => (string) $row['country'],
            label: static fn (array $row): string => sprintf('%s %s: Zone %s', $row['country'], self::range($row['zip_from'], $row['zip_to']), $row['zone']),
            before: static fn (array $row): string => 'Zone '.$row['zone'],
        );
    }

    private function partnerChanges(\DateTimeImmutable $validTo): array
    {
        // Gleiche Felder wie die eingefrorene Kopie (ZoneVersionService::copyMasterData).
        $current = $this->connection->fetchAllAssociative(
            'SELECT p.rel_id AS id, p.rel_relid AS relid, p.rel_bez AS bez, p.rel_name AS name, p.rel_ustid AS ustid, p.rel_fon AS fon,
                    p.rel_active AS active, p.rel_lat AS lat, p.rel_lng AS lng,
                    b.adr_name AS billing_name, b.adr_street AS billing_street, b.adr_postcode AS billing_postcode, b.adr_location AS billing_location, b.adr_cntcode AS billing_cntcode,
                    d.adr_name AS delivery_name, d.adr_street AS delivery_street, d.adr_postcode AS delivery_postcode, d.adr_location AS delivery_location, d.adr_cntcode AS delivery_cntcode,
                    (SELECT GROUP_CONCAT(ph.rph_hubcode ORDER BY h.hub_sort, h.hub_code SEPARATOR \',\') FROM srel_partner_hub ph JOIN shub_hub h ON h.hub_code = ph.rph_hubcode WHERE ph.rph_relid = p.rel_id) AS hubs,
                    (SELECT GROUP_CONCAT(pp.rpp_prdcode ORDER BY pr.prd_sort, pr.prd_code SEPARATOR \',\') FROM srel_partner_product pp JOIN sprd_product pr ON pr.prd_code = pp.rpp_prdcode WHERE pp.rpp_relid = p.rel_id) AS excluded_products
             FROM srel_partner p
             LEFT JOIN sadr_address b ON b.adr_adrid = p.rel_billing_adrid
             LEFT JOIN sadr_address d ON d.adr_adrid = p.rel_delivery_adrid'
        );
        $previous = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT pve_rel_id AS id, pve_relid AS relid, pve_bez AS bez, pve_name AS name, pve_ustid AS ustid, pve_fon AS fon, pve_active AS active,
                    pve_lat AS lat, pve_lng AS lng,
                    pve_billing_name AS billing_name, pve_billing_street AS billing_street, pve_billing_postcode AS billing_postcode,
                    pve_billing_location AS billing_location, pve_billing_cntcode AS billing_cntcode,
                    pve_delivery_name AS delivery_name, pve_delivery_street AS delivery_street, pve_delivery_postcode AS delivery_postcode,
                    pve_delivery_location AS delivery_location, pve_delivery_cntcode AS delivery_cntcode,
                    pve_hubs AS hubs, pve_excluded_products AS excluded_products
             FROM srel_partner_version WHERE pve_valid_to = ?',
            [$validTo->format('Y-m-d')],
        ) as $row) {
            $previous[(int) $row['id']] = $row;
        }

        $since = 'seit Version gültig ab '.$validTo->format('d.m.Y');
        $rows = [];
        foreach ($current as $row) {
            $id = (int) $row['id'];
            $old = $previous[$id] ?? null;
            unset($previous[$id]);
            if (null === $old) {
                $rows[$id] = ['state' => 'new', 'title' => 'Neu '.$since, 'scope' => ''];
                continue;
            }
            $fields = [];
            foreach (self::PARTNER_FIELDS as $field => $label) {
                if ((string) $row[$field] !== (string) $old[$field]) {
                    $fields[$label] = true;
                }
            }
            if ([] !== $fields) {
                $rows[$id] = ['state' => 'changed', 'title' => 'Geändert '.$since.': '.implode(', ', array_keys($fields)), 'scope' => ''];
            }
        }
        $deleted = array_values(array_map(static fn (array $row): array => [
            'label' => trim(($row['bez'] ?? '').' '.$row['name'].' (Relid '.$row['relid'].')'),
            'scope' => '',
        ], $previous));

        return $this->result($validTo, $rows, $deleted);
    }

    /**
     * Hubs bzw. Produkte: aktuelle Stammdaten gegen die eingefrorene Kopie der Version, Schlüssel ist das Kürzel.
     * Eine Version ohne Kopie (angelegt vor der Versionierung dieser Daten) markiert nichts.
     *
     * @param array<string, string> $fields Feld => Bezeichnung
     */
    private function masterDataChanges(\DateTimeImmutable $validTo, string $currentSql, string $previousSql, array $fields): array
    {
        $previous = [];
        try {
            foreach ($this->connection->fetchAllAssociative($previousSql, [$validTo->format('Y-m-d')]) as $row) {
                $previous[(string) $row['id']] = $row;
            }
        } catch (\Throwable) {
            // Versionstabelle fehlt noch (Migration nicht gelaufen).
        }
        if ([] === $previous) {
            return $this->result($validTo, [], []);
        }

        $since = 'seit Version gültig ab '.$validTo->format('d.m.Y');
        $rows = [];
        foreach ($this->connection->fetchAllAssociative($currentSql) as $row) {
            $id = (string) $row['id'];
            $old = $previous[$id] ?? null;
            unset($previous[$id]);
            if (null === $old) {
                $rows[$id] = ['state' => 'new', 'title' => 'Neu '.$since, 'scope' => ''];
                continue;
            }
            $changed = [];
            foreach ($fields as $field => $label) {
                if ((string) $row[$field] !== (string) $old[$field]) {
                    $changed[$label] = true;
                }
            }
            if ([] !== $changed) {
                $rows[$id] = ['state' => 'changed', 'title' => 'Geändert '.$since.': '.implode(', ', array_keys($changed)), 'scope' => ''];
            }
        }
        $deleted = array_values(array_map(static fn (array $row): array => ['label' => trim($row['id'].' '.($row['name'] ?? '')), 'scope' => ''], $previous));

        return $this->result($validTo, $rows, $deleted);
    }

    /**
     * PLZ-Zuordnung (nicht versioniert): jede Zeile gegen die Werte, die die Zonen der Version für ihre PLZ ergeben.
     * Markiert sind nur echte Abweichungen – "Daten holen" ohne geänderte Zonen markiert nichts, eigene Bearbeitungen schon.
     */
    private function postalZoneChanges(\DateTimeImmutable $validTo): array
    {
        $productsById = [];
        foreach ($this->connection->iterateNumeric('SELECT pzp_pzoid, pzp_prdcode FROM spzo_postal_zone_product ORDER BY pzp_prdcode') as [$id, $code]) {
            $productsById[(int) $id][] = (string) $code;
        }
        $fields = [
            'pzo_delivery_hours' => [PostalZoneTakeover::TYPE_DELIVERY_HOURS, 'Laufzeit Zustellung'],
            'pzo_pickup_hours' => [PostalZoneTakeover::TYPE_PICKUP_HOURS, 'Laufzeit Abholung'],
            'pzo_delivery_relid' => [PostalZoneTakeover::TYPE_DELIVERY_PARTNER, 'Verteilergebiet Zustellung'],
            'pzo_pickup_relid' => [PostalZoneTakeover::TYPE_PICKUP_PARTNER, 'Verteilergebiet Abholung'],
        ];

        $since = 'seit Version gültig ab '.$validTo->format('d.m.Y');
        $rows = [];
        $old = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT pzo_id, pzo_cntcode, pzo_plz, pzo_delivery_hours, pzo_pickup_hours, pzo_delivery_relid, pzo_pickup_relid FROM spzo_postal_zone ORDER BY pzo_cntcode'
        ) as $row) {
            $country = (string) $row['pzo_cntcode'];
            $old[$country] ??= $this->takeover->resolveValues($country, $validTo);
            $before = $old[$country][(string) $row['pzo_plz']] ?? [];
            $changes = [];
            foreach ($fields as $column => [$type, $text]) {
                $now = null === $row[$column] ? null : (int) $row[$column];
                if ($now !== ($before[$type]['v'] ?? null)) {
                    $changes[] = sprintf('%s %s → %s', $text, $this->formatZoneValue($type, $before[$type]['v'] ?? null), $this->formatZoneValue($type, $now));
                }
            }
            $products = $productsById[(int) $row['pzo_id']] ?? [];
            sort($products);
            $products = [] === $products ? null : implode('|', $products);
            if ($products !== ($before[PostalZoneTakeover::TYPE_PRODUCTS]['v'] ?? null)) {
                $changes[] = sprintf('Produktausschluss %s → %s', $before[PostalZoneTakeover::TYPE_PRODUCTS]['v'] ?? '–', $products ?? '–');
            }
            if ([] !== $changes) {
                $rows[(int) $row['pzo_id']] = ['state' => 'changed', 'title' => 'Geändert '.$since.': '.implode(', ', $changes), 'scope' => $country];
            }
        }

        return $this->result($validTo, $rows, []);
    }

    /**
     * @param list<array<string, mixed>> $current
     * @param list<array<string, mixed>> $previous
     */
    private function compare(\DateTimeImmutable $validTo, array $current, array $previous, \Closure $key, \Closure $signature, \Closure $scope, \Closure $label, \Closure $before): array
    {
        // 1. Unveränderte Zeilen paarweise zuordnen (gleiche Inhalte, auch mehrfach vorkommende).
        $unmatched = [];
        foreach ($previous as $index => $row) {
            $unmatched[$signature($row)][] = $index;
        }
        $open = [];
        foreach ($current as $row) {
            $sig = $signature($row);
            if (!empty($unmatched[$sig])) {
                array_pop($unmatched[$sig]);
            } else {
                $open[] = $row;
            }
        }

        // 2. Übrige Zeilen der Version nach Schlüssel: gleicher Schlüssel = geändert, sonst gelöscht.
        $byKey = [];
        foreach ($unmatched as $indexes) {
            foreach ($indexes as $index) {
                $byKey[$key($previous[$index])][] = $index;
            }
        }

        $since = 'seit Version gültig ab '.$validTo->format('d.m.Y');
        $rows = [];
        foreach ($open as $row) {
            $k = $key($row);
            if (!empty($byKey[$k])) {
                $old = $previous[array_shift($byKey[$k])];
                $rows[(int) $row['id']] = ['state' => 'changed', 'title' => 'Geändert '.$since.' – vorher: '.$before($old), 'scope' => $scope($row)];
            } else {
                $rows[(int) $row['id']] = ['state' => 'new', 'title' => 'Neu '.$since, 'scope' => $scope($row)];
            }
        }

        $deleted = [];
        foreach ($byKey as $indexes) {
            foreach ($indexes as $index) {
                $deleted[] = ['label' => $label($previous[$index]), 'scope' => $scope($previous[$index])];
            }
        }
        usort($deleted, static fn (array $a, array $b): int => strnatcmp($a['label'], $b['label']));

        return $this->result($validTo, $rows, $deleted);
    }

    private function result(\DateTimeImmutable $validTo, array $rows, array $deleted, ?int $count = null, ?\DateTimeImmutable $since = null): array
    {
        return [
            'baseline' => $validTo,
            'rows' => $rows,
            'deleted' => $deleted,
            'count' => $count ?? count($rows) + count($deleted),
            'since' => $since,
        ];
    }

    private static function range(?string $from, ?string $to): string
    {
        if (null === $from && null === $to) {
            return 'alle PLZ';
        }

        return null === $to || $to === $from ? (string) $from : $from.'–'.$to;
    }
}

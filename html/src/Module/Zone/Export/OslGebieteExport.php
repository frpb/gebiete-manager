<?php

namespace App\Module\Zone\Export;

use App\Module\PostalZone\Service\PostalZoneDistance;
use Doctrine\DBAL\Connection;

/**
 * Download "osl_gebiete": eine Zeile je Verteilergebiet (OSL-V-GEB), z. B. osl_gebiete_01012027.csv.
 *
 *   STAAT;PLZVON;PLZBIS;ZUREL;ZURELBEZ;ABREL;ABRELBEZ;LFZZUB;LFZZUB2;LFZNUB;LFZSUB;LFZWUB;LFZAB;OEC08;OEC10;OEC12;OECSA;ZONE;
 *   ZUSCHLAG;BALLUNGSRAUM;DIENSTLEISTER;FAEHRKOSTEN;GEBIETSZUSCHLAG;MAUT
 *   AT;1000;1099;256;WIA;256;WIA;24;;;;;24;1;1;1;0;1;0;0;0;0;0;0
 *
 * - STAAT/PLZVON/PLZBIS, ZUREL/ZURELBEZ: Verteilergebiet Zustellung mit Partnernummer und Kürzel (nicht zusammengefasst).
 * - ABREL/ABRELBEZ: Partner aus Verteilergebiet Abholung (OSL-AB-GEB), wenn ein Abhol-Bereich das Gebiet berührt,
 *   sonst wie Zustellung.
 * - LFZ<Hub>: Laufzeit Zustellung (OSL-LAUFZ-DELIVERY) des Gebiets – nur wenn der Zustellpartner am Hub teilnimmt
 *   (LFZZUB = ZUB, LFZZUB2 = MUB, LFZNUB = NUB, LFZSUB = SUB, LFZWUB = WUB), sonst leer.
 * - LFZAB: Laufzeit Abholung (OSL-LAUFZ-PICKUP), sonst Laufzeit Zustellung.
 * - OEC…: 1 = Produkt wird angeboten, 0 = nicht. 0, wenn eine Produktausschluss-Zone (OSL-PROD) das Gebiet berührt,
 *   der Zustellpartner das Produkt ausschließt oder das Produkt deaktiviert ist.
 * - ZONE: internationale Zone (sizo_international_zone, aus derselben Version wie die Zonen) zu Land und PLZ-Bereich.
 *   Überschneiden sich Bereiche, gilt der genaue bzw. engste. Ohne passende Zone leer.
 *   Deutschland: Zone 1–5 aus der Straßenentfernung vom Zustellpartner zur PLZ (PostalZoneDistance::zoneFor, Entfernungen
 *   aus dem Zwischenspeicher sdis_distance der Distance-API; Abgangsort = Liefer- bzw. Rechnungsanschrift des
 *   Partners; bei einer Version die mit ihr gesicherten Entfernungen und Anschriften). Das Gebiet wird geteilt, wo
 *   sich die Zone ändert; PLZ ohne gespeicherte Entfernung übernehmen die Zone der vorherigen PLZ (am Anfang die der
 *   nächsten). Ist für ein Gebiet keine Entfernung gespeichert, bleibt ZONE leer.
 * - BALLUNGSRAUM … MAUT: Aufschläge (ssur_surcharge) nach ihrer Bezeichnung, je Spalte mit der Rangfolge
 *   Land → PLZ → Partner → Partner im Land → Partner im PLZ-Bereich (der spätere überschreibt): ohne PLZ gilt ein
 *   Aufschlag für das ganze Land, mit PLZ (bzw. PLZ-Bereich) ersetzt er dort den Landeswert (Gebiete werden an den
 *   Grenzen geteilt). Ein Partner-Aufschlag gilt nur in Gebieten des Zustellpartners (ZUREL): ohne Land in allen,
 *   mit Land in diesem Land, mit PLZ nur in diesem Bereich. Aufschläge aus derselben Version wie die Zonen.
 *   ZUSCHLAG = Summe der fünf Spalten.
 *   Dezimalpunkt (z. B. 2.67), 0 = kein Aufschlag.
 *
 * Zonen kommen aus der gewählten Version; Hub-Teilnahme, Partner-Ausschlüsse und Aktiv-Status der Produkte
 * sind nicht versioniert und gelten immer im aktuellen Stand.
 */
final class OslGebieteExport implements ZoneExportInterface
{
    /** Laufzeit-Spalte => Hub-Kürzel. */
    private const HUB_COLUMNS = [
        'LFZZUB' => 'ZUB',
        'LFZZUB2' => 'MUB',
        'LFZNUB' => 'NUB',
        'LFZSUB' => 'SUB',
        'LFZWUB' => 'WUB',
    ];

    /** Produkt-Spalten (bis einschließlich OECSA). */
    private const PRODUCT_COLUMNS = ['OEC08', 'OEC10', 'OEC12', 'OECSA'];

    /** Aufschlag-Spalten (hinter ZUSCHLAG) => Bezeichnung des Aufschlags in vereinfachter Schreibweise. */
    private const SURCHARGE_COLUMNS = [
        'BALLUNGSRAUM' => 'ballungsraum',
        'DIENSTLEISTER' => 'dienstleister',
        'FAEHRKOSTEN' => 'faehrkosten',
        'GEBIETSZUSCHLAG' => 'gebietszuschlag',
        'MAUT' => 'maut',
    ];

    /** Land, dessen Zone aus der Entfernung (Distance-API) statt aus den internationalen Zonen kommt. */
    private const DISTANCE_ZONE_COUNTRY = 'DE';

    public function __construct(private readonly Connection $connection)
    {
    }

    public static function getKey(): string
    {
        return 'osl';
    }

    /** Reihenfolge der Dashboard-Spalten: höhere Zahl weiter links. */
    public static function getPriority(): int
    {
        return 10;
    }

    public function getLabel(): string
    {
        return 'osl_gebiete';
    }

    public function getFilename(?\DateTimeImmutable $validTo, string $extension): string
    {
        // Aktueller Bestand: heutiges Datum im Dateinamen.
        return 'osl_gebiete_'.($validTo ?? new \DateTimeImmutable('today'))->format('dmY').'.'.$extension;
    }

    public function getHeader(?\DateTimeImmutable $validTo): array
    {
        return ['STAAT', 'PLZVON', 'PLZBIS', 'ZUREL', 'ZURELBEZ', 'ABREL', 'ABRELBEZ', ...array_keys(self::HUB_COLUMNS), 'LFZAB', ...self::PRODUCT_COLUMNS, 'ZONE', 'ZUSCHLAG', ...array_keys(self::SURCHARGE_COLUMNS)];
    }

    public function getRows(?\DateTimeImmutable $validTo): iterable
    {
        return $this->buildRows($validTo);
    }

    /**
     * Nur die Zeilen der Verteilergebiete, die die PLZ enthalten (PLZ-Details der Karte): gleiche Berechnung wie
     * getRows(), aber ohne alle übrigen Gebiete aller Länder aufzuteilen.
     *
     * @return iterable<list<string>>
     */
    public function getRowsForPostalCode(?\DateTimeImmutable $validTo, string $country, string $postalCode): iterable
    {
        return $this->buildRows($validTo, $country, $postalCode);
    }

    /**
     * @return \Generator<list<string>>
     */
    private function buildRows(?\DateTimeImmutable $validTo, ?string $onlyCountry = null, ?string $onlyPostalCode = null): \Generator
    {
        $onlyKey = null === $onlyPostalCode ? null : self::pad($onlyPostalCode);
        $pickupAreas = $this->fetchZones(TflowGebieteAbholungExport::ZONE_TYPE, $validTo);
        $deliveryTimes = $this->fetchZones('OSL-LAUFZ-DELIVERY', $validTo);
        $pickupTimes = $this->fetchZones('OSL-LAUFZ-PICKUP', $validTo);
        $productZones = $this->fetchZones('OSL-PROD', $validTo);
        // Partner- und Produkt-Stammdaten: aktueller Stand oder die mit der Version eingefrorene Kopie.
        if (null === $validTo) {
            $hubs = $this->fetchPartnerCodes('SELECT rph_relid AS id, rph_hubcode AS code FROM srel_partner_hub');
            $partnerExclusions = $this->fetchPartnerCodes('SELECT rpp_relid AS id, rpp_prdcode AS code FROM srel_partner_product');
            $inactive = array_flip($this->connection->fetchFirstColumn('SELECT prd_code FROM sprd_product WHERE prd_active = 0'));
        } else {
            [$hubs, $partnerExclusions] = $this->fetchVersionPartnerCodes($validTo);
            $inactive = array_flip($this->connection->fetchFirstColumn(
                'SELECT ppv_prdcode FROM sprd_product_version WHERE ppv_valid_to = ? AND ppv_active = 0',
                [$validTo->format('Y-m-d')],
            ));
        }
        $internationalZones = $this->fetchInternationalZones($validTo);
        [$surchargesByZip, $surchargesByCountry, $surchargesByPartner, $surchargesByPartnerCountry, $surchargesByPartnerZip] = $this->fetchSurcharges($validTo);
        [$partnerOrigins, $distances] = $this->fetchDistances($validTo);

        foreach ($this->fetchZones(TflowGebieteExport::ZONE_TYPE, $validTo) as $country => $areas) {
            $country = (string) $country;
            if (null !== $onlyCountry && $country !== $onlyCountry) {
                continue;
            }
            $others = [
                $pickupAreas[$country] ?? [],
                $deliveryTimes[$country] ?? [],
                $pickupTimes[$country] ?? [],
                $productZones[$country] ?? [],
                $internationalZones[$country] ?? [],
                $surchargesByZip[$country] ?? [],
            ];
            foreach ($areas as $area) {
                if (null !== $onlyKey && (strcmp($area['key'][0], $onlyKey) > 0 || strcmp($area['key'][1], $onlyKey) < 0)) {
                    continue;
                }
                // Deutschland: Entfernungszonen des Zustellpartners für dieses Gebiet (gehen statt der internationalen Zone).
                $distanceZones = self::DISTANCE_ZONE_COUNTRY === $country
                    ? self::distanceZones($area, $distances[$partnerOrigins[$area['partnerId']] ?? ''][$country] ?? [])
                    : [];
                // Partner-Aufschläge des Zustellpartners (ZUREL): ohne Land, für das Land, für PLZ-Bereiche im Land.
                $partnerSurcharges = [
                    'all' => $surchargesByPartner[$area['partnerId']]['all'] ?? [],
                    'country' => $surchargesByPartnerCountry[$area['partnerId']][$country] ?? [],
                    'zip' => $surchargesByPartnerZip[$area['partnerId']][$country] ?? [],
                ];
                // Gebiet an den Grenzen der übrigen Zonen aufteilen: jeder Teil hat durchgehend gleiche Werte.
                $parts = [];
                foreach (self::split($area, [...$others, $distanceZones, $partnerSurcharges['zip']]) as $segment) {
                    $excluded = $partnerExclusions[$area['partnerId']] ?? [];
                    foreach (self::findAll($productZones[$country] ?? [], $segment) as $productZone) {
                        $excluded += $productZone['products'];
                    }
                    $parts[] = [
                        'segment' => $segment,
                        'pickup' => self::find($pickupAreas[$country] ?? [], $segment),
                        'deliveryTime' => self::find($deliveryTimes[$country] ?? [], $segment)['value'] ?? null,
                        'pickupTime' => self::find($pickupTimes[$country] ?? [], $segment)['value'] ?? null,
                        'excluded' => $excluded,
                        'zone' => self::DISTANCE_ZONE_COUNTRY === $country
                            ? (self::find($distanceZones, $segment)['value'] ?? '')
                            : (self::find($internationalZones[$country] ?? [], $segment)['value'] ?? ''),
                        'surcharges' => self::resolveSurcharges(
                            $surchargesByCountry[$country] ?? [],
                            self::findAll($surchargesByZip[$country] ?? [], $segment),
                            $segment,
                            $partnerSurcharges,
                        ),
                    ];
                }
                // Lücken ohne Laufzeit Zustellung (z. B. PLZ, die es als Zustell-PLZ nicht gibt) übernehmen den
                // Wert des Nachbarn im selben Gebiet – sonst entstünden Zeilen mit leerer Laufzeit.
                $parts = self::fillGaps($parts, 'deliveryTime');

                $previous = null;
                foreach ($parts as $part) {
                    $deliveryTime = $part['deliveryTime'] ?? '';
                    $line = [
                        $country,
                        $part['segment']['from'],
                        $part['segment']['to'],
                        $area['relid'],
                        $area['bez'],
                        $part['pickup']['relid'] ?? $area['relid'],
                        $part['pickup']['bez'] ?? $area['bez'],
                    ];
                    foreach (self::HUB_COLUMNS as $hub) {
                        $line[] = isset($hubs[$area['partnerId']][$hub]) ? $deliveryTime : '';
                    }
                    $line[] = $part['pickupTime'] ?? $deliveryTime;
                    foreach (self::PRODUCT_COLUMNS as $product) {
                        $line[] = isset($part['excluded'][$product]) || isset($inactive[$product]) ? '0' : '1';
                    }
                    $line[] = $part['zone'];
                    $line[] = self::formatNumber(array_sum($part['surcharges']));
                    foreach (array_keys(self::SURCHARGE_COLUMNS) as $column) {
                        $line[] = self::formatNumber($part['surcharges'][$column] ?? 0.0);
                    }

                    // Aufeinanderfolgende Teile mit gleichen Werten wieder zu einer Zeile zusammenfassen.
                    if (null !== $previous && \array_slice($previous, 3) === \array_slice($line, 3)) {
                        $previous[2] = $line[2];
                        continue;
                    }
                    if (null !== $previous) {
                        yield $previous;
                    }
                    $previous = $line;
                }
                if (null !== $previous) {
                    yield $previous;
                }
            }
        }
    }

    /**
     * Teilt ein Gebiet an den Grenzen aller Zonen, die es berühren: Beginnt eine Zone innerhalb des Gebiets, beginnt
     * dort ein neuer Teil; endet sie innerhalb, beginnt dahinter ein neuer Teil.
     *
     * Nur für rein numerische PLZ gleicher Länge (Gebiet und betroffene Zonen) – nur dort lässt sich "PLZ + 1"
     * bilden. Sonst bleibt das Gebiet ein Teil (wie bisher).
     *
     * @param array{from: string, to: string, key: array{string, string}} $area
     * @param list<list<array{from: string, to: string, key: array{string, string}}>> $zoneLists
     *
     * @return list<array{from: string, to: string, key: array{string, string}}>
     */
    private static function split(array $area, array $zoneLists): array
    {
        $length = \strlen($area['from']);
        if (!ctype_digit($area['from']) || !ctype_digit($area['to']) || \strlen($area['to']) !== $length || $area['from'] >= $area['to']) {
            return [$area];
        }
        $from = (int) $area['from'];
        $to = (int) $area['to'];

        $cuts = [];
        foreach ($zoneLists as $zones) {
            foreach (self::findAll($zones, $area) as $zone) {
                if (!ctype_digit($zone['from']) || !ctype_digit($zone['to'])) {
                    return [$area];
                }
                $zoneFrom = (int) $zone['from'];
                $zoneTo = (int) $zone['to'];
                if ($zoneFrom > $from && $zoneFrom <= $to) {
                    $cuts[$zoneFrom] = true;
                }
                if ($zoneTo >= $from && $zoneTo < $to) {
                    $cuts[$zoneTo + 1] = true;
                }
            }
        }
        if ([] === $cuts) {
            return [$area];
        }
        ksort($cuts);

        $segments = [];
        $start = $from;
        foreach ([...array_keys($cuts), $to + 1] as $next) {
            $segmentFrom = str_pad((string) $start, $length, '0', STR_PAD_LEFT);
            $segmentTo = str_pad((string) ($next - 1), $length, '0', STR_PAD_LEFT);
            $segments[] = ['from' => $segmentFrom, 'to' => $segmentTo, 'key' => [self::pad($segmentFrom), self::pad($segmentTo)]] + $area;
            $start = $next;
        }

        return $segments;
    }

    /**
     * Leere Werte eines Felds mit dem vorherigen Teil füllen, führende Lücken mit dem ersten gefüllten Teil.
     *
     * @param list<array<string, mixed>> $parts
     *
     * @return list<array<string, mixed>>
     */
    private static function fillGaps(array $parts, string $field): array
    {
        $last = null;
        foreach ($parts as $i => $part) {
            if (null === $part[$field]) {
                $parts[$i][$field] = $last;
            } else {
                $last = $part[$field];
            }
        }
        $next = null;
        for ($i = \count($parts) - 1; $i >= 0; --$i) {
            if (null === $parts[$i][$field]) {
                $parts[$i][$field] = $next;
            } else {
                $next = $parts[$i][$field];
            }
        }

        return $parts;
    }

    /**
     * Zonen eines Typs in einer Version je Land, sortiert nach PLZ, mit Partner, Wert und Produkten.
     *
     * @return array<string, list<array{from: string, to: string, key: array{string, string}, partnerId: ?int, relid: string, bez: string, value: string, products: array<string, true>}>>
     */
    private function fetchZones(string $zoneType, ?\DateTimeImmutable $validTo): array
    {
        $sql = 'SELECT z.zon_zonid AS id, z.zon_cntcode AS country, z.zon_zip_from AS zip_from, z.zon_zip_to AS zip_to, z.zon_value AS value,
                       z.zon_relid AS partner_id, COALESCE(pv.pve_relid, p.rel_relid) AS relid,
                       CASE WHEN pv.pve_id IS NULL THEN p.rel_bez ELSE pv.pve_bez END AS bez
                FROM szon_zone z
                LEFT JOIN srel_partner p ON p.rel_id = z.zon_relid
                -- gesicherte Version: Relid/Kürzel wie beim Anlegen der Version (aktueller Stand: kein Treffer)
                LEFT JOIN srel_partner_version pv ON pv.pve_rel_id = z.zon_relid AND pv.pve_valid_to = z.zon_valid_to
                WHERE z.zon_ztyid = ? AND '.(null === $validTo ? 'z.zon_valid_to IS NULL' : 'z.zon_valid_to = ?').'
                ORDER BY z.zon_cntcode, z.zon_zip_from, z.zon_zip_to';
        $params = [$zoneType];
        if (null !== $validTo) {
            $params[] = $validTo->format('Y-m-d');
        }

        // Produktverweise der Zonen dieses Typs und dieser Version (Zonen-ID => Produktcodes).
        $productsByZone = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT l.zzp_zonid AS id, l.zzp_prdcode AS code FROM szon_zone_product l JOIN szon_zone z ON z.zon_zonid = l.zzp_zonid
             WHERE z.zon_ztyid = ? AND '.(null === $validTo ? 'z.zon_valid_to IS NULL' : 'z.zon_valid_to = ?'),
            $params,
        ) as $link) {
            $productsByZone[(int) $link['id']][(string) $link['code']] = true;
        }

        $zones = [];
        foreach ($this->connection->iterateAssociative($sql, $params) as $zone) {
            $from = (string) $zone['zip_from'];
            $to = '' !== (string) ($zone['zip_to'] ?? '') ? (string) $zone['zip_to'] : $from;
            $zones[(string) $zone['country']][] = [
                'from' => $from,
                'to' => $to,
                'key' => [self::pad($from), self::pad($to)],
                'partnerId' => null !== $zone['partner_id'] ? (int) $zone['partner_id'] : null,
                'relid' => (string) ($zone['relid'] ?? ''),
                'bez' => (string) ($zone['bez'] ?? ''),
                'value' => (string) ($zone['value'] ?? ''),
                'products' => $productsByZone[(int) $zone['id']] ?? [],
            ];
        }

        return $zones;
    }

    /**
     * Internationale Zonen der Version ($validTo, null = aktueller Stand); Wert = Zonennummer.
     * Überschneiden sich Bereiche, gilt wie überall der genaue bzw. engste (find()). Verkehrte Bereiche werden übersprungen.
     *
     * @return array<string, list<array{from: string, to: string, key: array{string, string}, value: string}>>
     */
    private function fetchInternationalZones(?\DateTimeImmutable $validTo): array
    {
        $zones = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT izo_cntcode AS country, izo_zip_from AS zip_from, izo_zip_to AS zip_to, izo_zone AS zone
             FROM sizo_international_zone
             WHERE '.(null === $validTo ? 'izo_valid_to IS NULL' : 'izo_valid_to = ?').'
             ORDER BY izo_cntcode, izo_zip_from, izo_zip_to',
            null === $validTo ? [] : [$validTo->format('Y-m-d')],
        ) as $zone) {
            $from = (string) $zone['zip_from'];
            $to = (string) $zone['zip_to'];
            $key = [self::pad($from), self::pad($to)];
            if ($key[1] < $key[0]) {
                continue;
            }
            $zones[(string) $zone['country']][] = ['from' => $from, 'to' => $to, 'key' => $key, 'value' => (string) $zone['zone']];
        }

        return $zones;
    }

    /**
     * Aufschläge der Version (wie die Zonen: gültig bis leer = aktueller Stand, sonst = Datum der Version),
     * je Spalte summiert:
     * - je Land und PLZ-Bereich (PLZ von–bis, ohne "bis" nur die eine PLZ; zum Teilen der Gebiete),
     * - je Land für Aufschläge ohne PLZ (gelten im ganzen Land),
     * - je Partner-ID für Partner-Aufschläge ohne Land (['all'], gelten in allen Gebieten, die der Partner zustellt),
     * - je Partner-ID und Land für Partner-Aufschläge ohne PLZ,
     * - je Partner-ID und Land als PLZ-Bereiche für Partner-Aufschläge mit PLZ (zum Teilen der Gebiete des Partners).
     * Aufschläge mit einer Bezeichnung ohne eigene Spalte werden nicht ausgegeben, verkehrte Bereiche übersprungen.
     *
     * @return array{
     *     array<string, list<array{from: string, to: string, key: array{string, string}, surcharges: array<string, float>}>>,
     *     array<string, array<string, float>>,
     *     array<int, array{all: array<string, float>}>,
     *     array<int, array<string, array<string, float>>>,
     *     array<int, array<string, list<array{from: string, to: string, key: array{string, string}, surcharges: array<string, float>}>>>
     * }
     */
    private function fetchSurcharges(?\DateTimeImmutable $validTo): array
    {
        $columnByLabel = array_flip(self::SURCHARGE_COLUMNS);
        $byZip = [];
        $byCountry = [];
        $byPartner = [];
        $byPartnerCountry = [];
        $byPartnerZip = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT sur_cntcode AS country, sur_relid AS relid, sur_plz AS plz, sur_plz_to AS plz_to, sur_label AS label, sur_value AS value
             FROM ssur_surcharge WHERE '.(null === $validTo ? 'sur_valid_to IS NULL' : 'sur_valid_to = ?'),
            null === $validTo ? [] : [$validTo->format('Y-m-d')],
        ) as $row) {
            $column = $columnByLabel[self::normalizeLabel((string) $row['label'])] ?? null;
            if (null === $column) {
                continue;
            }
            $country = (string) ($row['country'] ?? '');
            $value = (float) $row['value'];
            $zip = (string) ($row['plz'] ?? '');
            $partnerId = null !== $row['relid'] ? (int) $row['relid'] : null;
            if (null !== $partnerId && '' === $country) {
                $byPartner[$partnerId]['all'][$column] = ($byPartner[$partnerId]['all'][$column] ?? 0.0) + $value;
                continue;
            }
            if ('' === $zip) {
                if (null !== $partnerId) {
                    $byPartnerCountry[$partnerId][$country][$column] = ($byPartnerCountry[$partnerId][$country][$column] ?? 0.0) + $value;
                } else {
                    $byCountry[$country][$column] = ($byCountry[$country][$column] ?? 0.0) + $value;
                }
                continue;
            }
            $zipTo = (string) ($row['plz_to'] ?? '');
            $zipTo = '' === $zipTo ? $zip : $zipTo;
            $key = [self::pad($zip), self::pad($zipTo)];
            if ($key[1] < $key[0]) {
                continue;
            }
            $id = $key[0].'-'.$key[1];
            if (null !== $partnerId) {
                $byPartnerZip[$partnerId][$country][$id] ??= ['from' => $zip, 'to' => $zipTo, 'key' => $key, 'surcharges' => []];
                $byPartnerZip[$partnerId][$country][$id]['surcharges'][$column] = ($byPartnerZip[$partnerId][$country][$id]['surcharges'][$column] ?? 0.0) + $value;
            } else {
                $byZip[$country][$id] ??= ['from' => $zip, 'to' => $zipTo, 'key' => $key, 'surcharges' => []];
                $byZip[$country][$id]['surcharges'][$column] = ($byZip[$country][$id]['surcharges'][$column] ?? 0.0) + $value;
            }
        }

        $zones = [];
        foreach ($byZip as $country => $list) {
            ksort($list, SORT_STRING);
            $zones[$country] = array_values($list);
        }
        $partnerZones = [];
        foreach ($byPartnerZip as $partnerId => $countries) {
            foreach ($countries as $country => $list) {
                ksort($list, SORT_STRING);
                $partnerZones[$partnerId][$country] = array_values($list);
            }
        }

        return [$zones, $byCountry, $byPartner, $byPartnerCountry, $partnerZones];
    }

    /**
     * Abgangsort je Partner (Land + PLZ der Liefer-, sonst Rechnungsanschrift) und gespeicherte Entfernungen
     * je Abgangsort und Empfangsland, sortiert nach PLZ.
     *
     * Aktueller Stand: Partneranschriften und Zwischenspeicher sdis_distance.
     * Version: die mit der Version eingefrorenen Anschriften (srel_partner_version) und Entfernungen
     * (sdis_distance_version). Ältere Versionen ohne gesicherte Entfernungen rechnen mit dem Zwischenspeicher.
     *
     * @return array{array<int, string>, array<string, array<string, list<array{plz: string, km: int}>>>}
     */
    private function fetchDistances(?\DateTimeImmutable $validTo): array
    {
        $origins = [];
        try {
            if (null === $validTo) {
                $originSql = 'SELECT p.rel_id AS id, a.adr_cntcode AS country, a.adr_postcode AS plz FROM srel_partner p
                     JOIN sadr_address a ON a.adr_adrid = COALESCE(p.rel_delivery_adrid, p.rel_billing_adrid)
                     WHERE a.adr_postcode IS NOT NULL AND a.adr_postcode <> \'\'';
                $originParams = [];
            } else {
                // Wie beim aktuellen Stand: Lieferanschrift, wenn der Partner eine hatte, sonst Rechnungsanschrift.
                $originSql = 'SELECT id, country, plz FROM (
                        SELECT pve_rel_id AS id,
                               CASE WHEN pve_delivery_postcode IS NOT NULL OR pve_delivery_cntcode IS NOT NULL THEN pve_delivery_cntcode ELSE pve_billing_cntcode END AS country,
                               CASE WHEN pve_delivery_postcode IS NOT NULL OR pve_delivery_cntcode IS NOT NULL THEN pve_delivery_postcode ELSE pve_billing_postcode END AS plz
                        FROM srel_partner_version WHERE pve_valid_to = ?
                     ) o WHERE plz IS NOT NULL AND plz <> \'\'';
                $originParams = [$validTo->format('Y-m-d')];
            }
            foreach ($this->connection->iterateAssociative($originSql, $originParams) as $row) {
                $origins[(int) $row['id']] = $row['country'].'|'.$row['plz'];
            }

            $frozen = null !== $validTo && (bool) $this->connection->fetchOne(
                'SELECT 1 FROM sdis_distance_version WHERE dve_valid_to = ? LIMIT 1',
                [$validTo->format('Y-m-d')],
            );
            $distanceSql = $frozen
                ? 'SELECT dve_from_cntcode AS fc, dve_from_plz AS fp, dve_to_cntcode AS tc, dve_to_plz AS tp, dve_km AS km
                   FROM sdis_distance_version WHERE dve_valid_to = ? AND dve_to_cntcode = ? ORDER BY dve_to_plz'
                : 'SELECT dis_from_cntcode AS fc, dis_from_plz AS fp, dis_to_cntcode AS tc, dis_to_plz AS tp, dis_km AS km
                   FROM sdis_distance WHERE dis_km IS NOT NULL AND dis_to_cntcode = ? ORDER BY dis_to_plz';
            $distanceParams = $frozen ? [$validTo->format('Y-m-d'), self::DISTANCE_ZONE_COUNTRY] : [self::DISTANCE_ZONE_COUNTRY];
            $distances = [];
            foreach ($this->connection->iterateAssociative($distanceSql, $distanceParams) as $row) {
                $distances[$row['fc'].'|'.$row['fp']][(string) $row['tc']][] = ['plz' => (string) $row['tp'], 'km' => (int) $row['km']];
            }
        } catch (\Throwable) {
            return [[], []]; // Tabelle sdis_distance(_version) fehlt noch (Migration nicht gelaufen).
        }

        return [$origins, $distances];
    }

    /**
     * Entfernungszonen innerhalb eines Gebiets als lückenlose PLZ-Bereiche: ein Bereich je Folge gleicher Zone;
     * er reicht bis vor die PLZ, ab der eine andere Zone gilt (der erste beginnt am Gebietsanfang, der letzte endet am
     * Gebietsende). Nur für rein numerische PLZ gleicher Länge.
     *
     * @param array{from: string, to: string, key: array{string, string}} $area
     * @param list<array{plz: string, km: int}>                         $distances nach PLZ sortiert
     *
     * @return list<array{from: string, to: string, key: array{string, string}, value: string}>
     */
    private static function distanceZones(array $area, array $distances): array
    {
        $length = \strlen($area['from']);
        if ([] === $distances || !ctype_digit($area['from']) || !ctype_digit($area['to']) || \strlen($area['to']) !== $length) {
            return [];
        }
        $runs = [];
        foreach ($distances as $distance) {
            if (\strlen($distance['plz']) !== $length || $distance['plz'] < $area['from'] || $distance['plz'] > $area['to']) {
                continue;
            }
            $zone = (string) PostalZoneDistance::zoneFor($distance['km']);
            if ([] === $runs || end($runs)['value'] !== $zone) {
                $runs[] = ['from' => $distance['plz'], 'value' => $zone];
            }
        }
        $zones = [];
        foreach ($runs as $i => $run) {
            $from = 0 === $i ? $area['from'] : $run['from'];
            $to = isset($runs[$i + 1]) ? str_pad((string) ((int) $runs[$i + 1]['from'] - 1), $length, '0', STR_PAD_LEFT) : $area['to'];
            $zones[] = ['from' => $from, 'to' => $to, 'key' => [self::pad($from), self::pad($to)], 'value' => $run['value']];
        }

        return $zones;
    }

    /** "Fährkosten" → "faehrkosten", "Gebiets-Zuschlag" → "gebietszuschlag". */
    private static function normalizeLabel(string $label): string
    {
        $label = strtr(mb_strtolower(trim($label)), ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'ß' => 'ss']);

        return preg_replace('/[^a-z]/', '', $label) ?? '';
    }

    /**
     * Aufschläge eines Gebietsteils je Spalte, Rangfolge Land → PLZ → Partner → Partner im Land → Partner im
     * PLZ-Bereich (der spätere überschreibt):
     * - Landeswert (Aufschlag ohne PLZ),
     * - ersetzt durch den PLZ-Aufschlag, dessen Bereich den Teil abdeckt (bei mehreren der genaue bzw. engste),
     * - ersetzt durch den Partner-Aufschlag des Zustellpartners ohne Land (alle seine Gebiete),
     * - ersetzt durch dessen Partner-Aufschlag für das Land (ohne PLZ),
     * - ersetzt durch dessen Partner-Aufschlag für einen PLZ-Bereich, der den Teil abdeckt (der engste).
     * Je Spalte (Bezeichnung): z. B. AT-Maut 1.82, Maut 6991–6993 5.30 → dort 5.30; ein Partner-Aufschlag "Maut"
     * ersetzt nur die Maut, die übrigen Spalten bleiben.
     *
     * @param array<string, float>                                                                                $countryWide
     * @param list<array{from: string, to: string, key: array{string, string}, surcharges: array<string, float>}> $zipRanges
     * @param array{key: array{string, string}}                                                                   $segment
     * @param array{all?: array<string, float>, country?: array<string, float>, zip?: list<array{from: string, to: string, key: array{string, string}, surcharges: array<string, float>}>} $partner
     *
     * @return array<string, float>
     */
    private static function resolveSurcharges(array $countryWide, array $zipRanges, array $segment, array $partner): array
    {
        $result = self::applyRanges($countryWide, $zipRanges, $segment);
        $result = array_replace($result, $partner['all'] ?? [], $partner['country'] ?? []);

        return self::applyRanges($result, $partner['zip'] ?? [], $segment);
    }

    /**
     * Je Spalte den Wert des engsten PLZ-Bereichs übernehmen, der den Teil abdeckt (Spalten ohne Bereich bleiben).
     *
     * @param array<string, float>                                                                                $result
     * @param list<array{from: string, to: string, key: array{string, string}, surcharges: array<string, float>}> $ranges
     * @param array{key: array{string, string}}                                                                   $segment
     *
     * @return array<string, float>
     */
    private static function applyRanges(array $result, array $ranges, array $segment): array
    {
        if ([] === $ranges) {
            return $result;
        }
        foreach (array_keys(self::SURCHARGE_COLUMNS) as $column) {
            $withColumn = array_values(array_filter($ranges, static fn (array $range): bool => isset($range['surcharges'][$column])));
            if (null !== $range = self::find($withColumn, $segment)) {
                $result[$column] = $range['surcharges'][$column];
            }
        }

        return $result;
    }

    /** Dezimalpunkt, ohne Tausendertrennzeichen: 20 → "20", 2.67 → "2.67", 0 → "0". */
    private static function formatNumber(float $value): string
    {
        return rtrim(rtrim(number_format($value, 5, '.', ''), '0'), '.');
    }

    /**
     * Hub-Teilnahme und Produktausschluss aus der Partner-Kopie einer Version (srel_partner_version).
     *
     * @return array{array<int, array<string, true>>, array<int, array<string, true>>} [Hubs, Produktausschluss] je Partner-ID
     */
    private function fetchVersionPartnerCodes(\DateTimeImmutable $validTo): array
    {
        $hubs = [];
        $exclusions = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT pve_rel_id AS id, pve_hubs AS hubs, pve_excluded_products AS excluded FROM srel_partner_version WHERE pve_valid_to = ?',
            [$validTo->format('Y-m-d')],
        ) as $row) {
            foreach (array_filter(explode(',', (string) $row['hubs'])) as $code) {
                $hubs[(int) $row['id']][$code] = true;
            }
            foreach (array_filter(explode(',', (string) $row['excluded'])) as $code) {
                $exclusions[(int) $row['id']][$code] = true;
            }
        }

        return [$hubs, $exclusions];
    }

    /**
     * @return array<int, array<string, true>> Partner-ID => Codes
     */
    private function fetchPartnerCodes(string $sql): array
    {
        $map = [];
        foreach ($this->connection->iterateAssociative($sql) as $row) {
            $map[(int) $row['id']][(string) $row['code']] = true;
        }

        return $map;
    }

    /**
     * Zone, die das Gebiet berührt: genau gleicher Bereich bevorzugt, sonst der engste (bei überlappenden Zonen
     * gewinnt die genauere Angabe, wie in der PLZ-Zuordnung), bei nicht numerischen PLZ die erste.
     *
     * @template T of array{key: array{string, string}}
     *
     * @param list<T>                          $zones
     * @param array{key: array{string, string}} $area
     *
     * @return T|null
     */
    private static function find(array $zones, array $area): ?array
    {
        $best = null;
        foreach (self::findAll($zones, $area) as $zone) {
            if ($zone['key'] === $area['key']) {
                return $zone;
            }
            if (null === $best || self::span($zone) < self::span($best)) {
                $best = $zone;
            }
        }

        return $best;
    }

    /** Breite einer Zone (Anzahl PLZ); nicht numerisch: maximal. */
    private static function span(array $zone): int
    {
        return ctype_digit($zone['from']) && ctype_digit($zone['to']) ? (int) $zone['to'] - (int) $zone['from'] : \PHP_INT_MAX;
    }

    /**
     * Alle Zonen, die das Gebiet berühren (Überschneidung der PLZ-Bereiche).
     *
     * @template T of array{key: array{string, string}}
     *
     * @param list<T>                          $zones
     * @param array{key: array{string, string}} $area
     *
     * @return list<T>
     */
    private static function findAll(array $zones, array $area): array
    {
        [$from, $to] = $area['key'];

        return array_values(array_filter($zones, static fn (array $zone): bool => $zone['key'][0] <= $to && $from <= $zone['key'][1]));
    }

    /** PLZ für den Vergleich auf gleiche Länge bringen ("1000" < "10000"). */
    private static function pad(string $zip): string
    {
        return str_pad($zip, 10, '0', STR_PAD_LEFT);
    }
}

<?php

namespace App\Module\PostalArea\Service;

use App\Module\Zone\Export\OslGebieteExport;
use Doctrine\DBAL\Connection;

/**
 * Alles, was zu einer Postleitzahl vorgehalten wird (aktueller Stand), für die Detailansicht der Karte:
 * - Fläche (Mittelpunkt, Quelle), Daten der Deutschen Post (Orte, Ortsteile, PLZ-Art, Gemeinde, Kreis, Bundesland),
 * - die osl_gebiete-Zeile des Gebiets, in dem die PLZ liegt (Partner, Laufzeiten, Produkte, Zone, Aufschläge),
 * - alle PLZ-Bereiche je Zonentyp, die die PLZ enthalten (der engste gilt), mit Partner und Produkten,
 * - die PLZ-Zuordnung je Ort, die Aufschläge sowie Stammdaten der beteiligten Partner (Adresse, Hubs, Ausschlüsse).
 */
final class PostalCodeInfo
{
    public function __construct(
        private readonly Connection $connection,
        private readonly OslGebieteExport $oslGebiete,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    /**
     * @param ?\DateTimeImmutable $validTo gesicherte Version (null = aktueller Stand): PLZ-Bereiche, osl_gebiete, Aufschläge
     *                                   und Partner-Stammdaten dieser Version, Orte der Zustell-PLZ wie mit der Version gesichert;
     *                                   die PLZ-Zuordnung ist nicht versioniert und entfällt.
     */
    public function get(string $postalCode, string $country = 'DE', ?\DateTimeImmutable $validTo = null): array
    {
        $area = $this->connection->fetchAssociative(
            'SELECT gpa_lat AS lat, gpa_lng AS lng, gpa_source AS source FROM sgeo_postal_area WHERE gpa_cntcode = ? AND gpa_plz = ?',
            [$country, $postalCode],
        ) ?: null;

        // Version: Zustell-PLZ wie beim Anlegen der Version gesichert (ohne Ortsteile); sonst bzw. für andere PLZ-Arten
        // (Postfach, Großempfänger …, nicht gesichert) die aktuellen Postleitzahlen.
        $places = [];
        $placesFromVersion = false;
        if (null !== $validTo) {
            try {
                $places = $this->connection->fetchAllAssociative(
                    'SELECT pcv_oname AS name, pcv_ozusatz AS addition, NULL AS district, pcv_plz_art AS type, pcv_gemeinde AS municipality,
                            pcv_kreis AS county, pcv_regierungsbezirk AS region, pcv_bundesland AS state, pcv_source AS source
                     FROM spst_postal_code_version WHERE pcv_valid_to = ? AND pcv_cntcode = ? AND pcv_plz = ? ORDER BY pcv_oname',
                    [$validTo->format('Y-m-d'), $country, $postalCode],
                );
                $placesFromVersion = [] !== $places;
            } catch (\Throwable) {
                $places = []; // Tabelle fehlt noch (Migration nicht gelaufen).
            }
        }
        if ([] === $places) {
            $places = $this->connection->fetchAllAssociative(
                'SELECT pst_oname AS name, pst_ozusatz AS addition, pst_otl_name AS district, pst_plz_art AS type, pst_gemeinde AS municipality,
                        pst_kreis AS county, pst_regierungsbezirk AS region, pst_bundesland AS state, pst_source AS source
                 FROM spst_postal_code WHERE pst_cntcode = ? AND pst_plz = ? ORDER BY pst_oname, pst_otl_name',
                [$country, $postalCode],
            );
        }

        $zones = $this->zones($postalCode, $country, $validTo);
        $assignments = null === $validTo ? $this->assignments($postalCode, $country) : [];

        $partnerIds = [];
        foreach ($zones as $type) {
            foreach ($type['ranges'] as $range) {
                if ($range['effective'] && null !== $range['partnerId']) {
                    $partnerIds[] = $range['partnerId'];
                }
            }
        }
        foreach ($assignments as $assignment) {
            array_push($partnerIds, ...array_filter([$assignment['deliveryPartnerId'], $assignment['pickupPartnerId']]));
        }

        // Deaktivierte Produkte (aktueller Stand bzw. Stand der Version) erscheinen in der Detailansicht nicht.
        $inactive = null === $validTo
            ? $this->connection->fetchFirstColumn('SELECT prd_code FROM sprd_product WHERE prd_active = 0')
            : $this->connection->fetchFirstColumn('SELECT ppv_prdcode FROM sprd_product_version WHERE ppv_valid_to = ? AND ppv_active = 0', [$validTo->format('Y-m-d')]);
        $inactive = array_map('strval', $inactive);
        $withoutInactive = static fn (?string $codes): ?string => null === $codes ? null
            : (implode(', ', array_diff(array_map('trim', preg_split('/[,|]/', $codes)), $inactive, [''])) ?: null);
        foreach ($zones as &$type) {
            foreach ($type['ranges'] as &$range) {
                $range['products'] = $withoutInactive($range['products']);
            }
            unset($range);
        }
        unset($type);
        foreach ($assignments as &$assignment) {
            $assignment['products'] = $withoutInactive($assignment['products']);
        }
        unset($assignment);
        $partners = null === $validTo ? $this->partners(array_values(array_unique($partnerIds))) : $this->versionPartners(array_values(array_unique($partnerIds)), $validTo);
        foreach ($partners as &$partner) {
            $partner['excluded_products'] = $withoutInactive($partner['excluded_products']);
        }
        unset($partner);

        return [
            'postalCode' => $postalCode,
            'version' => $validTo,
            // Produkt-Spalten der osl_gebiete-Zeile, ohne deaktivierte Produkte.
            'productColumns' => array_values(array_diff(['OEC08', 'OEC10', 'OEC12', 'OECSA'], $inactive)),
            'country' => $country,
            'area' => $area,
            'places' => $places,
            'placesFromVersion' => $placesFromVersion,
            'common' => self::common($places, ['municipality', 'county', 'region', 'state']),
            'oslGebiete' => $this->oslGebieteRow($postalCode, $country, $validTo),
            'zones' => $zones,
            'assignments' => $assignments,
            'surcharges' => $this->surcharges($postalCode, $country, $validTo, array_values(array_unique(array_filter(array_column($assignments, 'deliveryPartnerId'))))),
            'partners' => $partners,
        ];
    }

    /**
     * Die Zeile aus osl_gebiete (aktueller Stand), deren PLZ-Bereich die PLZ enthält, als Spalte => Wert.
     *
     * @return array<string, string>|null
     */
    private function oslGebieteRow(string $postalCode, string $country, ?\DateTimeImmutable $validTo): ?array
    {
        $header = $this->oslGebiete->getHeader($validTo);
        foreach ($this->oslGebiete->getRowsForPostalCode($validTo, $country, $postalCode) as $row) {
            if ($row[0] === $country && self::contains((string) $row[1], (string) $row[2], $postalCode)) {
                return array_combine($header, array_map('strval', $row));
            }
        }

        return null;
    }

    /**
     * PLZ-Bereiche (aktueller Stand) je Zonentyp, die die PLZ enthalten; "effective" = der engste, der gilt.
     *
     * @return list<array{type: string, code: string, ranges: list<array<string, mixed>>}>
     */
    private function zones(string $postalCode, string $country, ?\DateTimeImmutable $validTo): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT z.zon_zonid AS id, t.zty_ztyid AS type, t.zty_code AS code, z.zon_zip_from AS zip_from, z.zon_zip_to AS zip_to,
                    z.zon_value AS value, z.zon_valid_from AS valid_from, z.zon_relid AS partner_id,
                    COALESCE(pv.pve_relid, p.rel_relid) AS rel_id, CASE WHEN pv.pve_id IS NULL THEN p.rel_bez ELSE pv.pve_bez END AS partner_code,
                    COALESCE(pv.pve_name, p.rel_name) AS partner_name,
                    (SELECT GROUP_CONCAT(zzp_prdcode ORDER BY zzp_prdcode SEPARATOR ', ') FROM szon_zone_product WHERE zzp_zonid = z.zon_zonid) AS products
             FROM szon_zone z
             JOIN szon_zone_type t ON t.zty_ztyid = z.zon_ztyid
             LEFT JOIN srel_partner p ON p.rel_id = z.zon_relid
             LEFT JOIN srel_partner_version pv ON pv.pve_rel_id = z.zon_relid AND pv.pve_valid_to = z.zon_valid_to
             WHERE z.zon_cntcode = ? AND z.zon_valid_to <=> ? AND z.zon_zip_from <= ? AND COALESCE(NULLIF(z.zon_zip_to, ''), z.zon_zip_from) >= ?
             ORDER BY t.zty_ztyid, z.zon_zip_from, z.zon_zip_to",
            [$country, $validTo?->format('Y-m-d'), $postalCode, $postalCode],
        );

        $types = [];
        foreach ($rows as $row) {
            $from = (string) $row['zip_from'];
            $to = '' !== (string) ($row['zip_to'] ?? '') ? (string) $row['zip_to'] : $from;
            if (\strlen($from) !== \strlen($postalCode) || \strlen($to) !== \strlen($postalCode)) {
                continue; // anderes PLZ-Format, Textvergleich wäre unzuverlässig
            }
            $types[(string) $row['type']] ??= ['type' => (string) $row['type'], 'code' => (string) $row['code'], 'ranges' => []];
            $types[(string) $row['type']]['ranges'][] = [
                'from' => $from,
                'to' => $to,
                'span' => ctype_digit($from) && ctype_digit($to) ? (int) $to - (int) $from : \PHP_INT_MAX,
                'value' => $row['value'],
                'validFrom' => $row['valid_from'],
                'partnerId' => null !== $row['partner_id'] ? (int) $row['partner_id'] : null,
                'partner' => null !== $row['partner_id'] ? trim(sprintf('%s %s', $row['partner_code'], $row['partner_name'])) : null,
                'relId' => $row['rel_id'],
                'products' => $row['products'],
                'effective' => false,
            ];
        }
        foreach ($types as &$type) {
            $spans = array_column($type['ranges'], 'span');
            $type['ranges'][array_search(min($spans), $spans, true)]['effective'] = true;
        }
        unset($type);

        return array_values($types);
    }

    /**
     * PLZ-Zuordnung (spzo_postal_zone) je Ort.
     *
     * @return list<array<string, mixed>>
     */
    private function assignments(string $postalCode, string $country): array
    {
        return array_map(static fn (array $row): array => [
            'place' => $row['place'],
            'deliveryHours' => $row['delivery_hours'],
            'pickupHours' => $row['pickup_hours'],
            'deliveryPartnerId' => null !== $row['delivery_id'] ? (int) $row['delivery_id'] : null,
            'deliveryPartner' => null !== $row['delivery_id'] ? trim($row['delivery_code'].' '.$row['delivery_name']) : null,
            'pickupPartnerId' => null !== $row['pickup_id'] ? (int) $row['pickup_id'] : null,
            'pickupPartner' => null !== $row['pickup_id'] ? trim($row['pickup_code'].' '.$row['pickup_name']) : null,
            'products' => $row['products'],
            'takenAt' => $row['taken_at'],
            'editedAt' => $row['edited_at'],
        ], $this->connection->fetchAllAssociative(
            'SELECT z.pzo_ort AS place, z.pzo_delivery_hours AS delivery_hours, z.pzo_pickup_hours AS pickup_hours,
                    z.pzo_delivery_relid AS delivery_id, d.rel_bez AS delivery_code, d.rel_name AS delivery_name,
                    z.pzo_pickup_relid AS pickup_id, p.rel_bez AS pickup_code, p.rel_name AS pickup_name,
                    z.pzo_taken_at AS taken_at, z.pzo_edited_at AS edited_at,
                    (SELECT GROUP_CONCAT(pzp_prdcode ORDER BY pzp_prdcode SEPARATOR \', \') FROM spzo_postal_zone_product WHERE pzp_pzoid = z.pzo_id) AS products
             FROM spzo_postal_zone z
             LEFT JOIN srel_partner d ON d.rel_id = z.pzo_delivery_relid
             LEFT JOIN srel_partner p ON p.rel_id = z.pzo_pickup_relid
             WHERE z.pzo_cntcode = ? AND z.pzo_plz = ? ORDER BY z.pzo_ort',
            [$country, $postalCode],
        ));
    }

    /**
     * Aufschläge (aktueller Stand bzw. Version), die für die PLZ gelten: landesweite, solche mit passendem PLZ-Bereich
     * und die Partner-Aufschläge der Zustellpartner dieser PLZ.
     *
     * @param list<int> $deliveryPartnerIds
     *
     * @return list<array<string, mixed>>
     */
    private function surcharges(string $postalCode, string $country, ?\DateTimeImmutable $validTo, array $deliveryPartnerIds = []): array
    {
        $partnerIds = array_map('intval', $deliveryPartnerIds) ?: [0];
        $rows = $this->connection->fetchAllAssociative(
            'SELECT s.sur_label AS label, s.sur_type AS type, s.sur_value AS value, s.sur_plz AS zip_from, s.sur_plz_to AS zip_to, s.sur_cntcode AS country,
                    COALESCE(NULLIF(p.rel_bez, \'\'), p.rel_name) AS partner
             FROM ssur_surcharge s LEFT JOIN srel_partner p ON p.rel_id = s.sur_relid
             WHERE (s.sur_relid IS NULL AND s.sur_cntcode = ?
                    OR s.sur_relid IN ('.implode(',', $partnerIds).') AND (s.sur_cntcode IS NULL OR s.sur_cntcode = ?))
               AND '.(null === $validTo ? 's.sur_valid_to IS NULL' : 's.sur_valid_to = ?').' ORDER BY s.sur_label, s.sur_plz',
            null === $validTo ? [$country, $country] : [$country, $country, $validTo->format('Y-m-d')],
        );

        $rows = array_values(array_filter($rows, static fn (array $row): bool => null === $row['zip_from']
            || self::contains((string) $row['zip_from'], (string) ($row['zip_to'] ?? $row['zip_from']), $postalCode)));

        // Rangfolge wie im Export (OslGebieteExport::resolveSurcharges), je Bezeichnung: Land → PLZ (engster Bereich)
        // → Partner → Partner im Land → Partner mit PLZ (engster Bereich). Was überschrieben wird, bleibt sichtbar,
        // ist aber markiert.
        $rank = static function (array $row): array {
            $partner = null !== $row['partner'];
            if (null === $row['zip_from']) {
                return $partner ? [null === $row['country'] ? 3 : 4, 0] : [1, 0];
            }
            $to = (string) ($row['zip_to'] ?? $row['zip_from']);

            return [$partner ? 5 : 2, ctype_digit((string) $row['zip_from']) && ctype_digit($to) ? \PHP_INT_MAX - ((int) $to - (int) $row['zip_from']) : 0];
        };
        $best = [];
        foreach ($rows as $row) {
            $label = mb_strtolower(trim((string) $row['label']));
            if (!isset($best[$label]) || $rank($row) > $best[$label]) {
                $best[$label] = $rank($row);
            }
        }
        foreach ($rows as &$row) {
            $row['overridden'] = $rank($row) < $best[mb_strtolower(trim((string) $row['label']))];
        }
        unset($row);

        return $rows;
    }

    /**
     * Stammdaten der Partner: Relid, Kürzel, Name, Telefon, Adressen, Hubs, ausgeschlossene Produkte.
     *
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function partners(array $ids): array
    {
        if ([] === $ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));

        return $this->connection->fetchAllAssociative(
            "SELECT p.rel_id AS id, p.rel_relid AS rel_id, p.rel_bez AS code, p.rel_name AS name, p.rel_fon AS phone, p.rel_active AS active,
                    CONCAT_WS(', ', NULLIF(b.adr_name, ''), NULLIF(b.adr_street, ''), NULLIF(CONCAT_WS(' ', NULLIF(b.adr_postcode, ''), NULLIF(b.adr_location, '')), ''), NULLIF(b.adr_cntcode, '')) AS billing,
                    CONCAT_WS(', ', NULLIF(d.adr_name, ''), NULLIF(d.adr_street, ''), NULLIF(CONCAT_WS(' ', NULLIF(d.adr_postcode, ''), NULLIF(d.adr_location, '')), ''), NULLIF(d.adr_cntcode, '')) AS delivery,
                    (SELECT GROUP_CONCAT(h.hub_code ORDER BY h.hub_sort, h.hub_code SEPARATOR ', ') FROM srel_partner_hub ph JOIN shub_hub h ON h.hub_code = ph.rph_hubcode WHERE ph.rph_relid = p.rel_id) AS hubs,
                    (SELECT GROUP_CONCAT(rpp_prdcode ORDER BY rpp_prdcode SEPARATOR ', ') FROM srel_partner_product WHERE rpp_relid = p.rel_id) AS excluded_products
             FROM srel_partner p
             LEFT JOIN sadr_address b ON b.adr_adrid = p.rel_billing_adrid
             LEFT JOIN sadr_address d ON d.adr_adrid = p.rel_delivery_adrid
             WHERE p.rel_id IN ($placeholders) ORDER BY p.rel_relid",
            $ids,
        );
    }

    /**
     * Partner-Stammdaten aus der eingefrorenen Kopie einer Version (srel_partner_version), gleiche Felder wie partners().
     *
     * @param list<int> $ids
     *
     * @return list<array<string, mixed>>
     */
    private function versionPartners(array $ids, \DateTimeImmutable $validTo): array
    {
        if ([] === $ids) {
            return [];
        }
        $placeholders = implode(',', array_fill(0, \count($ids), '?'));

        return $this->connection->fetchAllAssociative(
            "SELECT pve_rel_id AS id, pve_relid AS rel_id, pve_bez AS code, pve_name AS name, pve_fon AS phone, pve_active AS active,
                    CONCAT_WS(', ', NULLIF(pve_billing_name, ''), NULLIF(pve_billing_street, ''), NULLIF(CONCAT_WS(' ', NULLIF(pve_billing_postcode, ''), NULLIF(pve_billing_location, '')), ''), NULLIF(pve_billing_cntcode, '')) AS billing,
                    CONCAT_WS(', ', NULLIF(pve_delivery_name, ''), NULLIF(pve_delivery_street, ''), NULLIF(CONCAT_WS(' ', NULLIF(pve_delivery_postcode, ''), NULLIF(pve_delivery_location, '')), ''), NULLIF(pve_delivery_cntcode, '')) AS delivery,
                    REPLACE(pve_hubs, ',', ', ') AS hubs, REPLACE(pve_excluded_products, ',', ', ') AS excluded_products
             FROM srel_partner_version
             WHERE pve_valid_to = ? AND pve_rel_id IN ($placeholders) ORDER BY pve_relid",
            [$validTo->format('Y-m-d'), ...$ids],
        );
    }

    /** PLZ im Bereich von–bis (gleiche Länge, Textvergleich). */
    private static function contains(string $from, string $to, string $postalCode): bool
    {
        return \strlen($from) === \strlen($postalCode) && strcmp($from, $postalCode) <= 0 && strcmp($to, $postalCode) >= 0;
    }

    /**
     * Werte, die in allen Post-Zeilen gleich sind (z. B. Kreis, Bundesland), damit sie nur einmal angezeigt werden.
     *
     * @param list<array<string, mixed>> $places
     * @param list<string>               $keys
     *
     * @return array<string, string>
     */
    private static function common(array $places, array $keys): array
    {
        $common = [];
        foreach ($keys as $key) {
            $values = array_unique(array_filter(array_map(static fn (array $place): string => (string) ($place[$key] ?? ''), $places)));
            if (1 === \count($values)) {
                $common[$key] = reset($values);
            }
        }

        return $common;
    }
}

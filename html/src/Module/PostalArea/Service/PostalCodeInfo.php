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
    public function get(string $postalCode, string $country = 'DE'): array
    {
        $area = $this->connection->fetchAssociative(
            'SELECT gpa_lat AS lat, gpa_lng AS lng, gpa_source AS source FROM sgeo_postal_area WHERE gpa_cntcode = ? AND gpa_plz = ?',
            [$country, $postalCode],
        ) ?: null;

        $places = $this->connection->fetchAllAssociative(
            'SELECT pst_oname AS name, pst_ozusatz AS addition, pst_otl_name AS district, pst_plz_art AS type, pst_gemeinde AS municipality,
                    pst_kreis AS county, pst_regierungsbezirk AS region, pst_bundesland AS state, pst_source AS source
             FROM spst_postal_code WHERE pst_cntcode = ? AND pst_plz = ? ORDER BY pst_oname, pst_otl_name',
            [$country, $postalCode],
        );

        $zones = $this->zones($postalCode, $country);
        $assignments = $this->assignments($postalCode, $country);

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

        return [
            'postalCode' => $postalCode,
            'country' => $country,
            'area' => $area,
            'places' => $places,
            'common' => self::common($places, ['municipality', 'county', 'region', 'state']),
            'oslGebiete' => $this->oslGebieteRow($postalCode, $country),
            'zones' => $zones,
            'assignments' => $assignments,
            'surcharges' => $this->surcharges($postalCode, $country),
            'partners' => $this->partners(array_values(array_unique($partnerIds))),
        ];
    }

    /**
     * Die Zeile aus osl_gebiete (aktueller Stand), deren PLZ-Bereich die PLZ enthält, als Spalte => Wert.
     *
     * @return array<string, string>|null
     */
    private function oslGebieteRow(string $postalCode, string $country): ?array
    {
        $header = $this->oslGebiete->getHeader(null);
        foreach ($this->oslGebiete->getRows(null) as $row) {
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
    private function zones(string $postalCode, string $country): array
    {
        $rows = $this->connection->fetchAllAssociative(
            "SELECT z.zon_zonid AS id, t.zty_ztyid AS type, t.zty_code AS code, z.zon_zip_from AS zip_from, z.zon_zip_to AS zip_to,
                    z.zon_value AS value, z.zon_valid_from AS valid_from, z.zon_relid AS partner_id, p.rel_relid AS rel_id, p.rel_bez AS partner_code,
                    p.rel_name AS partner_name,
                    (SELECT GROUP_CONCAT(zzp_prdcode ORDER BY zzp_prdcode SEPARATOR ', ') FROM szon_zone_product WHERE zzp_zonid = z.zon_zonid) AS products
             FROM szon_zone z
             JOIN szon_zone_type t ON t.zty_ztyid = z.zon_ztyid
             LEFT JOIN srel_partner p ON p.rel_id = z.zon_relid
             WHERE z.zon_cntcode = ? AND z.zon_valid_to IS NULL AND z.zon_zip_from <= ? AND COALESCE(NULLIF(z.zon_zip_to, ''), z.zon_zip_from) >= ?
             ORDER BY t.zty_ztyid, z.zon_zip_from, z.zon_zip_to",
            [$country, $postalCode, $postalCode],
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
     * Aufschläge (aktueller Stand), die für die PLZ gelten: landesweite und solche mit passendem PLZ-Bereich.
     *
     * @return list<array<string, mixed>>
     */
    private function surcharges(string $postalCode, string $country): array
    {
        $rows = $this->connection->fetchAllAssociative(
            'SELECT sur_label AS label, sur_type AS type, sur_value AS value, sur_plz AS zip_from, sur_plz_to AS zip_to
             FROM ssur_surcharge WHERE sur_cntcode = ? AND sur_valid_to IS NULL ORDER BY sur_label, sur_plz',
            [$country],
        );

        return array_values(array_filter($rows, static fn (array $row): bool => null === $row['zip_from']
            || self::contains((string) $row['zip_from'], (string) ($row['zip_to'] ?? $row['zip_from']), $postalCode)));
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

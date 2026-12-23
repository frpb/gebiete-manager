<?php

namespace App\Module\Zone\Export;

use App\Module\PostalZone\Service\PostalZoneTakeover;
use Doctrine\DBAL\Connection;

/**
 * Download "vtl": eine Zeile je deutscher Zustell-PLZ, z. B. vtl_20270101_2027_01_01.xlsx.
 *
 *   Kennung;Bezeichnung;gehört_zu;PartnerID;Ballungsraum
 *   01067;Dresden-01067;DDW;237;
 *
 * - Kennung: Zustell-PLZ (aktueller Post-Bestand, auch bei gesicherten Versionen).
 * - Bezeichnung: gepflegte Bezeichnung (spst_postal_code_label, app:postal-code:import-labels), sonst Ortsname der Post.
 * - gehört_zu: Kürzel des Zustellpartners (OSL-V-GEB), dahinter die Laufzeit Zustellung, wenn sie nicht 24 Stunden
 *   beträgt, und die in der PLZ ausgeschlossenen Produkte (OSL-PROD), z. B. "WTS48 kein OEC", "KRU kein OEC10".
 *   Ist OEC10 ausgeschlossen, gilt das auch für das frühere OEC8 (nur OEC10 genannt). Fehlen zusammen mit dem
 *   partnerweiten Ausschluss alle, steht "kein OEC". Rein partnerweite Ausschlüsse stehen nicht in der Spalte.
 * - PartnerID: Partnernummer (rel_relid).
 * - Ballungsraum: "B", wenn ein Aufschlag "Ballungsraum" für die PLZ hinterlegt ist (ohne partnerweite Aufschläge).
 *
 * xlsx: Änderungen gegenüber der vorherigen Version sind gelb hinterlegt (getChangedCells).
 */
final class VtlExport implements StyledZoneExportInterface
{
    private const COUNTRY = 'DE';
    private const DEFAULT_HOURS = 24;

    /** Produktcode => Schreibweise in der Datei; sind alle ausgeschlossen, steht nur "kein OEC". */
    private const PRODUCTS = ['OEC08' => 'OEC8', 'OEC10' => 'OEC10', 'OEC12' => 'OEC12'];

    public function __construct(
        private readonly Connection $connection,
        private readonly PostalZoneTakeover $takeover,
    ) {
    }

    public static function getKey(): string
    {
        return 'vtl-gebiete';
    }

    /** Reihenfolge der Dashboard-Spalten: höhere Zahl weiter links. */
    public static function getPriority(): int
    {
        return 5;
    }

    public function getLabel(): string
    {
        return 'vtl';
    }

    public function getFilename(?\DateTimeImmutable $validTo, string $extension): string
    {
        // Aktueller Bestand: heutiges Datum im Dateinamen.
        $date = $validTo ?? new \DateTimeImmutable('today');

        return sprintf('vtl_%s_%s.%s', $date->format('Ymd'), $date->format('Y_m_d'), $extension);
    }

    public function getHeader(?\DateTimeImmutable $validTo): array
    {
        return ['Kennung', 'Bezeichnung', 'gehört_zu', 'PartnerID', 'Ballungsraum'];
    }

    public function getSheetTitle(): string
    {
        return 'Tabelle1';
    }

    public function getNumericColumns(): array
    {
        return [3];
    }

    public function getRows(?\DateTimeImmutable $validTo): iterable
    {
        $names = $this->fetchNames();
        foreach ($this->buildValues($validTo) as $plz => $values) {
            $plz = (string) $plz;
            yield [$plz, $names[$plz] ?? '', ...$values];
        }
    }

    public function getChangedCells(?\DateTimeImmutable $validTo): array
    {
        $previousVersion = $this->previousVersion($validTo);
        if (null === $previousVersion) {
            return [];
        }
        $previous = $this->buildValues($previousVersion);
        // Zustell-PLZ der vorherigen Version (ältere Versionen haben keine gesichert): fehlt eine, ist sie neu.
        $previousPlz = array_flip($this->connection->fetchFirstColumn(
            'SELECT DISTINCT pcv_plz FROM spst_postal_code_version WHERE pcv_valid_to = ? AND pcv_cntcode = ?',
            [$previousVersion->format('Y-m-d'), self::COUNTRY],
        ));

        $changes = [];
        foreach ($this->buildValues($validTo) as $plz => $values) {
            if ([] !== $previousPlz && !isset($previousPlz[$plz])) {
                $changes[$plz] = [0, 1, 2, 3, 4];
                continue;
            }
            foreach ($values as $index => $value) {
                if ($value !== ($previous[$plz][$index] ?? '')) {
                    $changes[$plz][] = $index + 2; // hinter Kennung und Bezeichnung
                }
            }
        }

        return $changes;
    }

    /**
     * Version, mit der verglichen wird: für den aktuellen Bestand die zuletzt angelegte (wie VersionChangeTracker),
     * für eine gesicherte Version die davor angelegte. null = es gibt keine.
     */
    private function previousVersion(?\DateTimeImmutable $validTo): ?\DateTimeImmutable
    {
        $versions = array_map('strval', $this->connection->fetchFirstColumn(
            'SELECT v.valid_to
             FROM (SELECT DISTINCT zon_valid_to AS valid_to FROM szon_zone WHERE zon_valid_to IS NOT NULL) v
             LEFT JOIN szon_version_info i ON i.vin_valid_to = v.valid_to
             ORDER BY i.vin_created_at IS NULL, i.vin_created_at DESC, v.valid_to DESC'
        ));
        $index = 0;
        if (null !== $validTo) {
            $position = array_search($validTo->format('Y-m-d'), $versions, true);
            if (false === $position) {
                return null;
            }
            $index = $position + 1;
        }

        return isset($versions[$index]) ? new \DateTimeImmutable($versions[$index]) : null;
    }

    /**
     * @return array<int|string, array{string, string, string}> PLZ => [gehört_zu, PartnerID, Ballungsraum]
     */
    private function buildValues(?\DateTimeImmutable $validTo): array
    {
        $partners = $this->fetchPartners($validTo);
        $ranges = $this->fetchMetroRanges($validTo);

        $result = [];
        foreach ($this->takeover->resolveValues(self::COUNTRY, $validTo) as $plz => $types) {
            $partner = $partners[$types[PostalZoneTakeover::TYPE_DELIVERY_PARTNER]['v'] ?? 0] ?? null;
            $label = '';
            if (null !== $partner) {
                $hours = $types[PostalZoneTakeover::TYPE_DELIVERY_HOURS]['v'];
                $label = $partner['bez']
                    .(null === $hours || self::DEFAULT_HOURS === $hours ? '' : $hours)
                    .self::exclusionText((string) $types[PostalZoneTakeover::TYPE_PRODUCTS]['v'], $partner['excluded']);
            }
            $metro = '';
            foreach ($ranges as [$from, $to]) {
                if ((string) $plz >= $from && (string) $plz <= $to) {
                    $metro = 'B';
                    break;
                }
            }
            $result[$plz] = [$label, $partner['relid'] ?? '', $metro];
        }

        return $result;
    }

    /** Zusatz zum Kürzel aus dem Ausschluss der PLZ (mit "|" getrennt) und dem partnerweiten (mit "," getrennt). */
    private static function exclusionText(string $zoneCodes, string $partnerCodes): string
    {
        $zone = array_intersect_key(self::PRODUCTS, array_flip(explode('|', $zoneCodes)));
        if ([] === $zone) {
            return '';
        }
        $partner = array_intersect_key(self::PRODUCTS, array_flip(explode(',', $partnerCodes)));
        if (\count($zone + $partner) === \count(self::PRODUCTS)) {
            return ' kein OEC';
        }
        if (isset($zone['OEC10'])) {
            unset($zone['OEC08']);
        }

        return ' kein '.implode(' und ', $zone);
    }

    /**
     * Partnernummer, partnerweiter Produktausschluss und Kürzel, bei einer Version wie beim Anlegen eingefroren.
     *
     * @return array<int, array{relid: string, bez: string, excluded: string}>
     */
    private function fetchPartners(?\DateTimeImmutable $validTo): array
    {
        $partners = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT p.rel_id AS id, COALESCE(pv.pve_relid, p.rel_relid) AS relid,
                    CASE WHEN pv.pve_id IS NULL THEN p.rel_bez ELSE pv.pve_bez END AS bez,
                    CASE WHEN pv.pve_id IS NULL
                         THEN (SELECT GROUP_CONCAT(rpp_prdcode SEPARATOR \',\') FROM srel_partner_product WHERE rpp_relid = p.rel_id)
                         ELSE pv.pve_excluded_products END AS excluded
             FROM srel_partner p LEFT JOIN srel_partner_version pv ON pv.pve_rel_id = p.rel_id AND pv.pve_valid_to = ?',
            [$validTo?->format('Y-m-d')],
        ) as $row) {
            $partners[(int) $row['id']] = ['relid' => (string) $row['relid'], 'bez' => (string) $row['bez'], 'excluded' => (string) $row['excluded']];
        }

        return $partners;
    }

    /**
     * PLZ-Bereiche mit Aufschlag "Ballungsraum".
     *
     * @return list<array{string, string}>
     */
    private function fetchMetroRanges(?\DateTimeImmutable $validTo): array
    {
        $rows = $this->connection->fetchAllNumeric(
            "SELECT sur_plz, COALESCE(NULLIF(sur_plz_to, ''), sur_plz) FROM ssur_surcharge
             WHERE sur_cntcode = ? AND sur_relid IS NULL AND sur_label = 'Ballungsraum' AND sur_plz <> ''
               AND ".(null === $validTo ? 'sur_valid_to IS NULL' : 'sur_valid_to = ?'),
            null === $validTo ? [self::COUNTRY] : [self::COUNTRY, $validTo->format('Y-m-d')],
        );

        return array_map(static fn (array $row): array => [(string) $row[0], (string) $row[1]], $rows);
    }

    /**
     * @return array<int|string, string> PLZ => Bezeichnung
     */
    private function fetchNames(): array
    {
        $labels = $this->connection->fetchAllKeyValue(
            'SELECT pcl_plz, pcl_label FROM spst_postal_code_label WHERE pcl_cntcode = ?',
            [self::COUNTRY],
        );
        $places = $this->connection->fetchAllKeyValue(
            'SELECT pst_plz, MIN(pst_oname) FROM spst_postal_code WHERE pst_cntcode = ? AND pst_plz_art LIKE ? GROUP BY pst_plz',
            [self::COUNTRY, PostalZoneTakeover::DELIVERY_ART_PREFIX.'%'],
        );

        return $labels + $places;
    }
}

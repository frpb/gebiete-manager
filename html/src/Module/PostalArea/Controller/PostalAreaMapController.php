<?php

namespace App\Module\PostalArea\Controller;

use App\Module\PostalArea\Service\PostalCodeInfo;
use App\Module\Zone\Export\TflowGebieteAbholungExport;
use App\Module\Zone\Export\TflowGebieteExport;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Deutschlandkarte: PLZ-Flächen (sgeo_postal_area), eingefärbt nach dem Systempartner im Verteilergebiet
 * (OSL-V-GEB) bzw. im Abholgebiet (OSL-V-GEB, übersteuert durch OSL-AB-GEB – wie der Export tflowgebiete__abh).
 * Grundlage ist der aktuelle Stand der Zonen (gültig bis leer) oder eine gesicherte Version (?version=JJJJ-MM-TT) mit den
 * eingefrorenen Partner-Stammdaten (srel_partner_version). Ansehen dürfen alle angemeldeten Benutzer.
 */
#[Route('/map')]
final class PostalAreaMapController extends AbstractController
{
    private const COUNTRY = 'DE';
    private const TYPES = [
        'delivery' => 'Verteilergebiet',
        'pickup' => 'Abholgebiet',
    ];

    public function __construct(
        private readonly Connection $connection,
        private readonly ZoneVersionService $versions,
    ) {
    }

    #[Route('', name: 'app_postal_area_map', methods: ['GET'])]
    public function index(): Response
    {
        $stock = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS areas, MAX(gpa_source) AS source, MAX(gpa_imported_at) AS imported_at FROM sgeo_postal_area WHERE gpa_cntcode = ?',
            [self::COUNTRY],
        );

        return $this->render('postal_area/map.html.twig', [
            'types' => self::TYPES,
            'areaCount' => (int) ($stock['areas'] ?? 0),
            'areaSource' => $stock['source'] ?? null,
            'versions' => $this->versions->listVersions(),
        ]);
    }

    /**
     * Alle PLZ-Flächen als GeoJSON (Feature-ID = PLZ). Ändert sich nur beim Import: per ETag zwischengespeichert.
     */
    #[Route('/areas.json', name: 'app_postal_area_map_areas', methods: ['GET'])]
    public function areas(Request $request): Response
    {
        $version = (string) $this->connection->fetchOne(
            "SELECT CONCAT(COUNT(*), '-', COALESCE(MAX(gpa_imported_at), '')) FROM sgeo_postal_area WHERE gpa_cntcode = ?",
            [self::COUNTRY],
        );
        $response = new Response();
        $response->setEtag(md5($version));
        $response->setPrivate();
        $response->headers->addCacheControlDirective('no-cache');
        if ($response->isNotModified($request)) {
            return $response;
        }

        $parts = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT gpa_plz, gpa_lat, gpa_lng, gpa_geometry FROM sgeo_postal_area WHERE gpa_cntcode = ? ORDER BY gpa_plz',
            [self::COUNTRY],
        ) as $row) {
            $parts[] = '{"type":"Feature","id":'.json_encode((string) $row['gpa_plz']).',"properties":{"c":['.(float) $row['gpa_lat'].','.(float) $row['gpa_lng'].']},"geometry":'.$row['gpa_geometry'].'}';
        }
        $body = '{"type":"FeatureCollection","features":['.implode(',', $parts).']}';

        // Ohne Kompression wären es rund 10 MB; gzip spart etwa zwei Drittel.
        if (\function_exists('gzencode') && str_contains((string) $request->headers->get('Accept-Encoding'), 'gzip')) {
            $body = (string) gzencode($body, 6);
            $response->headers->set('Content-Encoding', 'gzip');
            $response->headers->set('Vary', 'Accept-Encoding');
        }
        $response->setContent($body);
        $response->headers->set('Content-Type', 'application/json');

        return $response;
    }

    /**
     * Zuordnung PLZ → Partner für Verteiler- oder Abholgebiet, dazu die Partner mit Farbe und Anzahl PLZ
     * sowie die Ortsnamen (Deutsche Post) für die Anzeige.
     */
    #[Route('/assignment.json', name: 'app_postal_area_map_assignment', methods: ['GET'])]
    public function assignment(Request $request): JsonResponse
    {
        $type = (string) $request->query->get('type', 'delivery');
        if (!isset(self::TYPES[$type])) {
            $type = 'delivery';
        }

        $version = $this->resolveVersion($request);
        $delivery = $this->fetchRanges(TflowGebieteExport::ZONE_TYPE, $version);
        $pickup = 'pickup' === $type ? $this->fetchRanges(TflowGebieteAbholungExport::ZONE_TYPE, $version) : [];

        $assignment = [];
        $counts = [];
        foreach ($this->connection->fetchFirstColumn('SELECT gpa_plz FROM sgeo_postal_area WHERE gpa_cntcode = ?', [self::COUNTRY]) as $postalCode) {
            $postalCode = (string) $postalCode;
            $partner = self::find($pickup, $postalCode) ?? self::find($delivery, $postalCode);
            $assignment[$postalCode] = $partner;
            if (null !== $partner) {
                $counts[$partner] = ($counts[$partner] ?? 0) + 1;
            }
        }

        $partners = [];
        // Farbe fest je Partner (Position in der Liste aller Partner): beim Wechsel der Version bleibt sie gleich.
        $rows = $this->connection->fetchAllAssociative(
            'SELECT x.rel_id, COALESCE(v.pve_relid, p.rel_relid) AS rel_relid, CASE WHEN v.pve_id IS NULL THEN p.rel_bez ELSE v.pve_bez END AS rel_bez, COALESCE(v.pve_name, p.rel_name) AS rel_name
             FROM (SELECT rel_id FROM srel_partner UNION SELECT DISTINCT pve_rel_id FROM srel_partner_version) x
             LEFT JOIN srel_partner p ON p.rel_id = x.rel_id
             LEFT JOIN srel_partner_version v ON v.pve_rel_id = x.rel_id AND v.pve_valid_to = ?
             ORDER BY COALESCE(p.rel_relid, (SELECT MIN(pve_relid) FROM srel_partner_version WHERE pve_rel_id = x.rel_id)), x.rel_id',
            [$version?->format('Y-m-d')],
        );
        foreach ($rows as $index => $row) {
            if (!isset($counts[(int) $row['rel_id']])) {
                continue;
            }
            $id = (int) $row['rel_id'];
            $partners[] = [
                'id' => $id,
                'relId' => (int) $row['rel_relid'],
                'code' => (string) ($row['rel_bez'] ?? ''),
                'name' => (string) $row['rel_name'],
                'color' => self::color($index),
                'count' => $counts[$id],
            ];
        }

        // Ortsnamen der Zustell-PLZ: bei einer Version wie mit ihr gesichert, sonst (oder ältere Version ohne
        // gesicherte PLZ) aus den aktuellen Postleitzahlen.
        $names = [];
        if (null !== $version) {
            try {
                foreach ($this->connection->iterateAssociative(
                    'SELECT pcv_plz, MIN(pcv_oname) AS name FROM spst_postal_code_version WHERE pcv_valid_to = ? AND pcv_cntcode = ? GROUP BY pcv_plz',
                    [$version->format('Y-m-d'), self::COUNTRY],
                ) as $row) {
                    $names[(string) $row['pcv_plz']] = (string) $row['name'];
                }
            } catch (\Throwable) {
                // Tabelle fehlt noch (Migration nicht gelaufen).
            }
        }
        if ([] === $names) {
            foreach ($this->connection->iterateAssociative(
                "SELECT pst_plz, MIN(pst_oname) AS name FROM spst_postal_code
                 WHERE pst_cntcode = ? AND pst_plz_art LIKE 'Zustellung%' GROUP BY pst_plz",
                [self::COUNTRY],
            ) as $row) {
                $names[(string) $row['pst_plz']] = (string) $row['name'];
            }
        }

        return new JsonResponse([
            'type' => $type,
            'label' => self::TYPES[$type].(null !== $version ? ' (Version gültig ab '.$version->format('d.m.Y').')' : ''),
            'version' => $version?->format('Y-m-d'),
            'partners' => $partners,
            'assignment' => $assignment,
            'names' => $names,
            'locations' => $this->fetchLocations($version),
            'hubs' => $this->fetchHubLocations($version),
        ]);
    }

    /** Detailansicht einer PLZ (HTML-Ausschnitt für die Seitenleiste der Karte). */
    #[Route('/postal-code/{postalCode}', name: 'app_postal_area_map_details', requirements: ['postalCode' => '\d{5}'], methods: ['GET'])]
    public function details(string $postalCode, PostalCodeInfo $info, Request $request): Response
    {
        return $this->render('postal_area/_details.html.twig', [
            'info' => $info->get($postalCode, self::COUNTRY, $this->resolveVersion($request)),
        ]);
    }

    /** Mittelpunkt einer PLZ-Fläche (für den Standort im Partnerformular). */
    #[Route('/postal-code/{postalCode}/center.json', name: 'app_postal_area_map_center', requirements: ['postalCode' => '\d{5}'], methods: ['GET'])]
    public function center(string $postalCode): JsonResponse
    {
        $row = $this->connection->fetchAssociative(
            'SELECT gpa_lat, gpa_lng FROM sgeo_postal_area WHERE gpa_cntcode = ? AND gpa_plz = ?',
            [self::COUNTRY, $postalCode],
        );
        if (false === $row) {
            return new JsonResponse(['error' => 'Keine Fläche zu dieser PLZ.'], Response::HTTP_NOT_FOUND);
        }

        return new JsonResponse(['postalCode' => $postalCode, 'lat' => (float) $row['gpa_lat'], 'lng' => (float) $row['gpa_lng']]);
    }

    /**
     * Hubs mit Standort als eigene Symbole; in einer Version aus deren Kopie (shub_hub_version), ohne Kopie keine.
     *
     * @return list<array{code: string, name: string, lat: float, lng: float, partners: int}>
     */
    private function fetchHubLocations(?\DateTimeImmutable $version): array
    {
        $rows = null === $version
            ? $this->connection->fetchAllAssociative(
                'SELECT h.hub_code AS code, h.hub_name AS name, h.hub_lat AS lat, h.hub_lng AS lng,
                        (SELECT COUNT(*) FROM srel_partner_hub ph WHERE ph.rph_hubcode = h.hub_code) AS partners
                 FROM shub_hub h WHERE h.hub_lat IS NOT NULL AND h.hub_lng IS NOT NULL ORDER BY h.hub_sort, h.hub_code',
            )
            : $this->connection->fetchAllAssociative(
                'SELECT v.hve_code AS code, v.hve_name AS name, v.hve_lat AS lat, v.hve_lng AS lng,
                        (SELECT COUNT(*) FROM srel_partner_version p WHERE p.pve_valid_to = v.hve_valid_to AND FIND_IN_SET(v.hve_code, p.pve_hubs)) AS partners
                 FROM shub_hub_version v WHERE v.hve_valid_to = ? AND v.hve_lat IS NOT NULL AND v.hve_lng IS NOT NULL ORDER BY v.hve_sort, v.hve_code',
                [$version->format('Y-m-d')],
            );

        return array_map(static fn (array $row): array => [
            'code' => (string) $row['code'],
            'name' => (string) $row['name'],
            'lat' => (float) $row['lat'],
            'lng' => (float) $row['lng'],
            'partners' => (int) $row['partners'],
        ], $rows);
    }

    /**
     * Partner mit Standort (rel_lat/rel_lng) als Punkte für die Karte.
     *
     * @return list<array{id: int, relId: int, code: string, name: string, active: bool, lat: float, lng: float, place: string}>
     */
    private function fetchLocations(?\DateTimeImmutable $version): array
    {
        $locations = [];
        $sql = null === $version ? null : "SELECT pve_rel_id AS rel_id, pve_relid AS rel_relid, pve_bez AS rel_bez, pve_name AS rel_name, pve_active AS rel_active,
                    pve_lat AS rel_lat, pve_lng AS rel_lng,
                    CONCAT_WS(' ', NULLIF(COALESCE(NULLIF(pve_delivery_postcode, ''), pve_billing_postcode), ''), NULLIF(COALESCE(NULLIF(pve_delivery_location, ''), pve_billing_location), '')) AS place
             FROM srel_partner_version WHERE pve_valid_to = ? AND pve_lat IS NOT NULL AND pve_lng IS NOT NULL ORDER BY pve_relid";
        foreach (null !== $sql ? $this->connection->iterateAssociative($sql, [$version->format('Y-m-d')]) : $this->connection->iterateAssociative(
            "SELECT p.rel_id, p.rel_relid, p.rel_bez, p.rel_name, p.rel_active, p.rel_lat, p.rel_lng,
                    CONCAT_WS(' ', NULLIF(a.adr_postcode, ''), NULLIF(a.adr_location, '')) AS place
             FROM srel_partner p
             LEFT JOIN sadr_address a ON a.adr_adrid = COALESCE(p.rel_delivery_adrid, p.rel_billing_adrid)
             WHERE p.rel_lat IS NOT NULL AND p.rel_lng IS NOT NULL
             ORDER BY p.rel_relid",
        ) as $row) {
            $locations[] = [
                'id' => (int) $row['rel_id'],
                'relId' => (int) $row['rel_relid'],
                'code' => (string) ($row['rel_bez'] ?? ''),
                'name' => (string) $row['rel_name'],
                'active' => (bool) $row['rel_active'],
                'lat' => (float) $row['rel_lat'],
                'lng' => (float) $row['rel_lng'],
                'place' => (string) ($row['place'] ?? ''),
            ];
        }

        return $locations;
    }

    /**
     * Bereiche eines Zonentyps im aktuellen Stand (DE), Partner = rel_id.
     *
     * @return list<array{from: string, to: string, partner: int|null}>
     */
    private function fetchRanges(string $zoneType, ?\DateTimeImmutable $version): array
    {
        $ranges = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT zon_zip_from, zon_zip_to, zon_relid FROM szon_zone
             WHERE zon_ztyid = ? AND zon_cntcode = ? AND zon_valid_to <=> ? AND zon_zip_from IS NOT NULL',
            [$zoneType, self::COUNTRY, $version?->format('Y-m-d')],
        ) as $row) {
            $from = (string) $row['zon_zip_from'];
            $to = '' !== (string) ($row['zon_zip_to'] ?? '') ? (string) $row['zon_zip_to'] : $from;
            if (strcmp($to, $from) < 0) {
                continue;
            }
            $ranges[] = ['from' => $from, 'to' => $to, 'partner' => null !== $row['zon_relid'] ? (int) $row['zon_relid'] : null];
        }

        return $ranges;
    }

    /**
     * Partner des engsten Bereichs, der die PLZ enthält (wie in den Exporten); null, wenn keiner passt.
     *
     * @param list<array{from: string, to: string, partner: int|null}> $ranges
     */
    private static function find(array $ranges, string $postalCode): ?int
    {
        $best = null;
        $bestSpan = \PHP_INT_MAX;
        foreach ($ranges as $range) {
            if (strcmp($range['from'], $postalCode) > 0 || strcmp($range['to'], $postalCode) < 0 || null === $range['partner']) {
                continue;
            }
            $span = (int) $range['to'] - (int) $range['from'];
            if ($span < $bestSpan) {
                [$best, $bestSpan] = [$range['partner'], $span];
            }
        }

        return $best;
    }

    /** Gewählte Version (?version=JJJJ-MM-TT), nur wenn es sie gibt; sonst null = aktueller Stand. */
    private function resolveVersion(Request $request): ?\DateTimeImmutable
    {
        $input = trim((string) $request->query->get('version', ''));
        $date = 1 === preg_match('/^\d{4}-\d{2}-\d{2}$/', $input) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $input) : false;

        return false !== $date && $this->versions->versionExists($date) ? $date : null;
    }

    /**
     * Gut unterscheidbare Farben: Farbton im goldenen Winkel versetzt, Helligkeit leicht wechselnd.
     * Auch für die Kartenbearbeitung der PLZ-Zuordnung (PostalZoneMapEditor), damit Partner dort gleich aussehen.
     */
    public static function color(int $index): string
    {
        $hue = fmod($index * 137.508, 360);
        $lightness = [52, 40, 64][$index % 3];

        return sprintf('hsl(%d, %d%%, %d%%)', (int) round($hue), 68, $lightness);
    }
}

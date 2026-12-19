<?php

namespace App\Module\Dashboard\Controller;

use App\Module\Zone\Controller\ZoneController;
use App\Module\Zone\Export\ZoneExportRegistry;
use App\Module\Zone\Service\VersionChangeTracker;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Dashboard: Kennzahlen zum Datenbestand (alle angemeldeten Benutzer) und Zonen-Versionen mit Downloads
 * (ROLE_ZONE_EDIT). Importe, Datensicherung und Schnittstellen stehen unter "Administration".
 */
final class DashboardController extends AbstractController
{
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(ZoneVersionService $zoneVersions, ZoneExportRegistry $zoneExports, Connection $connection, VersionChangeTracker $changeTracker): Response
    {
        // Zonen-Versionen nur für Benutzer, die Zonen bearbeiten dürfen.
        $canManageZoneVersions = $this->isGranted(ZoneController::EDIT_ROLE);
        $versions = $canManageZoneVersions ? $zoneVersions->listAllVersions() : [];

        return $this->render('dashboard/index.html.twig', [
            'stock' => $this->fetchStock($connection),
            // Änderungen seit der zuletzt angelegten Version (wie die Zähler im Menü), nur für Bearbeiter.
            'changes' => $canManageZoneVersions ? [
                'baseline' => $changeTracker->baseline(),
                'total' => array_sum($changeTracker->counts()),
            ] : null,
            'canManageZoneVersions' => $canManageZoneVersions,
            // Alle verschiedenen "gültig bis" inkl. aktuellem Bestand (erster Eintrag, validTo null).
            'zoneVersions' => $versions,
            'currentZoneCount' => $versions[0]['count'] ?? 0,
            // Downloads je Version (eine Spalte je Download-Klasse).
            'zoneExports' => $canManageZoneVersions ? $zoneExports->all() : [],
        ]);
    }

    /**
     * Kennzahlen zum aktuellen Datenbestand (gültig bis leer).
     *
     * @return array<string, mixed>
     */
    private function fetchStock(Connection $connection): array
    {
        $count = static fn (string $sql): int => (int) $connection->fetchOne($sql);

        return [
            // PLZ-Bereiche je Zonentyp (in der Reihenfolge der Zonentypen).
            'zoneTypes' => $connection->fetchAllAssociative(
                // code = zty_code (Filter ?type= der PLZ-Bereiche), nicht die ID zty_ztyid.
                'SELECT t.zty_code AS code, t.zty_label AS label, COUNT(z.zon_zonid) AS `rows`, COUNT(DISTINCT z.zon_cntcode) AS countries
                 FROM szon_zone_type t LEFT JOIN szon_zone z ON z.zon_ztyid = t.zty_ztyid AND z.zon_valid_to IS NULL
                 GROUP BY t.zty_ztyid, t.zty_code, t.zty_label, t.zty_sort ORDER BY t.zty_sort, t.zty_label'
            ),
            'zones' => $count('SELECT COUNT(*) FROM szon_zone WHERE zon_valid_to IS NULL'),
            'versions' => $count('SELECT COUNT(DISTINCT zon_valid_to) FROM szon_zone WHERE zon_valid_to IS NOT NULL'),
            'countriesActive' => $count('SELECT COUNT(*) FROM scnt_country WHERE cnt_active = 1'),
            'countries' => $count('SELECT COUNT(*) FROM scnt_country'),
            'partnersActive' => $count('SELECT COUNT(*) FROM srel_partner WHERE rel_active = 1'),
            'partners' => $count('SELECT COUNT(*) FROM srel_partner'),
            'hubs' => $count('SELECT COUNT(*) FROM shub_hub'),
            'productsActive' => $count('SELECT COUNT(*) FROM sprd_product WHERE prd_active = 1'),
            'products' => $count('SELECT COUNT(*) FROM sprd_product'),
            'postalCodes' => $count('SELECT COUNT(*) FROM spst_postal_code'),
            'deliveryPostalCodes' => $count("SELECT COUNT(DISTINCT pst_cntcode, pst_plz) FROM spst_postal_code WHERE pst_plz_art LIKE 'Zustellung%'"),
            'postalCodeSource' => $connection->fetchOne("SELECT MAX(pst_source) FROM spst_postal_code WHERE pst_cntcode = 'DE'") ?: null,
            'postalZones' => $count('SELECT COUNT(*) FROM spzo_postal_zone'),
            'internationalZones' => $count('SELECT COUNT(*) FROM sizo_international_zone WHERE izo_valid_to IS NULL'),
            'surcharges' => $count('SELECT COUNT(*) FROM ssur_surcharge WHERE sur_valid_to IS NULL'),
            'postalAreas' => $count('SELECT COUNT(*) FROM sgeo_postal_area'),
            'distances' => $count('SELECT COUNT(*) FROM sdis_distance WHERE dis_km IS NOT NULL'),
        ];
    }
}

<?php

namespace App\Module\Dashboard\Controller;

use App\Module\PostalArea\Controller\PostalAreaImportController;
use App\Module\Setting\Service\AppSettings;
use App\Module\Zone\Controller\ZoneController;
use Doctrine\DBAL\Connection;
use App\Module\Zone\Export\ZoneExportRegistry;
use App\Module\Zone\Service\ZoneVersionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DashboardController extends AbstractController
{
    #[Route('/dashboard', name: 'app_dashboard', methods: ['GET'])]
    public function index(ZoneVersionService $zoneVersions, ZoneExportRegistry $zoneExports, Connection $connection, AppSettings $settings): Response
    {
        // Zonen-Versionen und PLZ-Import nur für Benutzer, die Zonen bearbeiten dürfen.
        $canManageZoneVersions = $this->isGranted(ZoneController::EDIT_ROLE);
        $versions = $canManageZoneVersions ? $zoneVersions->listAllVersions() : [];

        return $this->render('dashboard/index.html.twig', [
            // Aktueller PLZ-Bestand je Land (Stand = Dateiname der letzten Rohdatei) und Länder für den Import.
            'postalCodeStock' => $canManageZoneVersions ? $connection->fetchAllAssociative(
                'SELECT pst_cntcode AS country, MAX(pst_source) AS source, COUNT(*) AS `rows` FROM spst_postal_code GROUP BY pst_cntcode ORDER BY pst_cntcode'
            ) : [],
            // PLZ-Flächen für die Karte (Quelle, Anzahl, Importzeitpunkt).
            'postalAreaStock' => $canManageZoneVersions ? $connection->fetchAllAssociative(
                'SELECT gpa_cntcode AS country, MAX(gpa_source) AS source, COUNT(*) AS `rows`, MAX(gpa_imported_at) AS importedAt FROM sgeo_postal_area GROUP BY gpa_cntcode ORDER BY gpa_cntcode'
            ) : [],
            'postalAreaUploadLimit' => PostalAreaImportController::uploadLimit(),
            'importCountries' => $canManageZoneVersions ? $connection->fetchAllKeyValue(
                'SELECT cnt_code, cnt_name FROM scnt_country WHERE cnt_active = 1 ORDER BY cnt_code = \'DE\' DESC, cnt_name'
            ) : [],
            'canManageZoneVersions' => $canManageZoneVersions,
            // Alle verschiedenen "gültig bis" inkl. aktuellem Bestand (erster Eintrag, validTo null).
            'zoneVersions' => $versions,
            'currentZoneCount' => $versions[0]['count'] ?? 0,
            // Downloads je Version (eine Spalte je Download-Klasse).
            'zoneExports' => $canManageZoneVersions ? $zoneExports->all() : [],
            // Schnittstellen (nur Administratoren): Distance-API – Adresse und Zustand des Tokens (nie der Token selbst).
            'distanceApi' => $this->isGranted('ROLE_ADMIN') ? [
                'service' => AppSettings::DISTANCE_SERVICE_OSL === $settings->get(AppSettings::DISTANCE_SERVICE) ? 'osl' : 'geo',
                'geoUrl' => $settings->get(AppSettings::DISTANCE_GEO_URL, AppSettings::DISTANCE_GEO_URL_DEFAULT),
                'url' => $settings->get(AppSettings::DISTANCE_API_URL, AppSettings::DISTANCE_API_URL_DEFAULT),
                'token' => $settings->secretStatus(AppSettings::DISTANCE_API_TOKEN),
            ] : null,
        ]);
    }
}

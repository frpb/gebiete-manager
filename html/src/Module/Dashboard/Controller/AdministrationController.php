<?php

namespace App\Module\Dashboard\Controller;

use App\Module\PostalArea\Controller\PostalAreaImportController;
use App\Module\Setting\Service\AppSettings;
use App\Module\Zone\Controller\ZoneController;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Administration: Importe (Postleitzahlen, PLZ-Flächen) mit ROLE_ZONE_EDIT, Datensicherung, Schnittstellen und
 * Server-Versionen mit ROLE_ADMIN. Die Formulare posten an ihre bisherigen Controller, die hierher zurückleiten.
 */
final class AdministrationController extends AbstractController
{
    #[Route('/administration', name: 'app_administration', methods: ['GET'])]
    public function index(Connection $connection, AppSettings $settings): Response
    {
        $canImport = $this->isGranted(ZoneController::EDIT_ROLE);
        $isAdmin = $this->isGranted('ROLE_ADMIN');
        if (!$canImport && !$isAdmin) {
            throw $this->createAccessDeniedException();
        }

        return $this->render('administration/index.html.twig', [
            'canImport' => $canImport,
            // Aktueller PLZ-Bestand je Land (Stand = Dateiname der letzten Rohdatei).
            'postalCodeStock' => $canImport ? $connection->fetchAllAssociative(
                'SELECT pst_cntcode AS country, MAX(pst_source) AS source, COUNT(*) AS `rows` FROM spst_postal_code GROUP BY pst_cntcode ORDER BY pst_cntcode'
            ) : [],
            // PLZ-Flächen für die Karte (Quelle, Anzahl, Importzeitpunkt).
            'postalAreaStock' => $canImport ? $connection->fetchAllAssociative(
                'SELECT gpa_cntcode AS country, MAX(gpa_source) AS source, COUNT(*) AS `rows`, MAX(gpa_imported_at) AS importedAt FROM sgeo_postal_area GROUP BY gpa_cntcode ORDER BY gpa_cntcode'
            ) : [],
            'postalAreaUploadLimit' => PostalAreaImportController::uploadLimit(),
            'importCountries' => $canImport ? $connection->fetchAllKeyValue(
                'SELECT cnt_code, cnt_name FROM scnt_country WHERE cnt_active = 1 ORDER BY cnt_code = \'DE\' DESC, cnt_name'
            ) : [],
            // Schnittstellen (nur Administratoren): Distance-API – Adresse und Zustand des Tokens (nie der Token selbst).
            'distanceApi' => $isAdmin ? [
                'service' => AppSettings::DISTANCE_SERVICE_OSL === $settings->get(AppSettings::DISTANCE_SERVICE) ? 'osl' : 'geo',
                'geoUrl' => $settings->get(AppSettings::DISTANCE_GEO_URL, AppSettings::DISTANCE_GEO_URL_DEFAULT),
                'url' => $settings->get(AppSettings::DISTANCE_API_URL, AppSettings::DISTANCE_API_URL_DEFAULT),
                'token' => $settings->secretStatus(AppSettings::DISTANCE_API_TOKEN),
            ] : null,
        ]);
    }
}

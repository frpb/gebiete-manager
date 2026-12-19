<?php

namespace App\Module\Setting\Controller;

use App\Module\Distance\Service\DistanceApiClient;
use App\Module\Distance\Service\DistanceApiException;
use App\Module\Setting\Service\AppSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Administration → Schnittstellen (nur Administratoren): Entfernungsdienst wählen (interner Geo-Service oder Distance-API
 * des OSL-Clearings), Adressen und Token pflegen und testen.
 * Der Token wird verschlüsselt gespeichert und nie wieder angezeigt; ein leeres Feld lässt ihn unverändert.
 */
#[IsGranted('ROLE_ADMIN')]
#[Route('/settings')]
final class SettingController extends AbstractController
{
    public function __construct(private readonly AppSettings $settings)
    {
    }

    #[Route('/distance-api', name: 'app_setting_distance_api', methods: ['POST'])]
    public function distanceApi(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('setting-distance-api', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }
        $service = AppSettings::DISTANCE_SERVICE_OSL === $request->request->get('service') ? AppSettings::DISTANCE_SERVICE_OSL : AppSettings::DISTANCE_SERVICE_GEO;

        // Geo-Service: intern, http erlaubt (z. B. http://geo-web/distance).
        $geoUrl = trim((string) $request->request->get('geoUrl', ''));
        if ('' !== $geoUrl && !preg_match('~^https?://[^\s/]+(/\S*)?$~i', $geoUrl)) {
            $this->addFlash('danger', 'Die Adresse des Geo-Service muss mit http:// oder https:// beginnen.');

            return $this->redirectToRoute('app_administration');
        }
        // OSL-Clearing: öffentlich, nur https.
        $url = trim((string) $request->request->get('url', ''));
        if ('' !== $url && !preg_match('~^https://[^\s/]+(/\S*)?$~i', $url)) {
            $this->addFlash('danger', 'Die Adresse der Distance-API muss mit https:// beginnen.');

            return $this->redirectToRoute('app_administration');
        }

        $this->settings->set(AppSettings::DISTANCE_SERVICE, AppSettings::DISTANCE_SERVICE_GEO === $service ? null : $service);
        $this->settings->set(AppSettings::DISTANCE_GEO_URL, '' === $geoUrl || AppSettings::DISTANCE_GEO_URL_DEFAULT === $geoUrl ? null : $geoUrl);
        $this->settings->set(AppSettings::DISTANCE_API_URL, '' === $url || AppSettings::DISTANCE_API_URL_DEFAULT === $url ? null : $url);

        $changes = [AppSettings::DISTANCE_SERVICE_OSL === $service ? 'Distance-API (OSL-Clearing) aktiv' : 'Geo-Service aktiv', 'Adressen gespeichert'];
        if ($request->request->getBoolean('deleteToken')) {
            $this->settings->setSecret(AppSettings::DISTANCE_API_TOKEN, null);
            $changes[] = 'Token gelöscht';
        } elseif ('' !== $token = trim((string) $request->request->get('token', ''))) {
            $this->settings->setSecret(AppSettings::DISTANCE_API_TOKEN, $token);
            $changes[] = 'Token gespeichert';
        }
        $this->addFlash('success', 'Entfernungen: '.implode(', ', $changes).'.');

        return $this->redirectToRoute('app_administration');
    }

    /** Eine Beispielabfrage (DE 34117 Kassel → DE 01067 Dresden) mit dem gewählten Dienst. */
    #[Route('/distance-api/test', name: 'app_setting_distance_api_test', methods: ['POST'])]
    public function testDistanceApi(Request $request, DistanceApiClient $client): Response
    {
        if (!$this->isCsrfTokenValid('setting-distance-api', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }
        try {
            $answer = $client->distance('DE', '34117', 'DE', '01067', 'Kassel', 'Dresden');
            null !== $answer['km']
                ? $this->addFlash('success', sprintf('%s erreichbar: Kassel (34117) → Dresden (01067) = %d km.', $client->serviceLabel(), $answer['km']))
                : $this->addFlash('warning', sprintf('%s antwortet, aber ohne Entfernung: %s', $client->serviceLabel(), $answer['error']));
        } catch (DistanceApiException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_administration');
    }
}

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
 * Dashboard → Schnittstellen (nur Administratoren): Adresse und Token der Distance-API pflegen und testen.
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
        $url = trim((string) $request->request->get('url', ''));
        if ('' !== $url && !preg_match('~^https://[^\s/]+(/\S*)?$~i', $url)) {
            $this->addFlash('danger', 'Die Adresse der Distance-API muss mit https:// beginnen.');

            return $this->redirectToRoute('app_dashboard');
        }
        $this->settings->set(AppSettings::DISTANCE_API_URL, '' === $url || AppSettings::DISTANCE_API_URL_DEFAULT === $url ? null : $url);

        $changes = ['Adresse gespeichert'];
        if ($request->request->getBoolean('deleteToken')) {
            $this->settings->setSecret(AppSettings::DISTANCE_API_TOKEN, null);
            $changes[] = 'Token gelöscht';
        } elseif ('' !== $token = trim((string) $request->request->get('token', ''))) {
            $this->settings->setSecret(AppSettings::DISTANCE_API_TOKEN, $token);
            $changes[] = 'Token gespeichert';
        }
        $this->addFlash('success', 'Distance-API: '.implode(', ', $changes).'.');

        return $this->redirectToRoute('app_dashboard');
    }

    /** Eine Beispielabfrage (DE 34117 → DE 01067), um Adresse und Token zu prüfen. */
    #[Route('/distance-api/test', name: 'app_setting_distance_api_test', methods: ['POST'])]
    public function testDistanceApi(Request $request, DistanceApiClient $client): Response
    {
        if (!$this->isCsrfTokenValid('setting-distance-api', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }
        try {
            $answer = $client->distance('DE', '34117', 'DE', '01067');
            null !== $answer['km']
                ? $this->addFlash('success', sprintf('Distance-API erreichbar: Kassel (34117) → Dresden (01067) = %d km.', $answer['km']))
                : $this->addFlash('warning', 'Distance-API antwortet, aber ohne Entfernung: '.$answer['error']);
        } catch (DistanceApiException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_dashboard');
    }
}

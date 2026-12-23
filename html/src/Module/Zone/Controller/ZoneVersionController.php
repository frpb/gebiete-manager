<?php

namespace App\Module\Zone\Controller;

use App\Module\PostalZone\Service\DistanceRefresher;
use App\Module\PostalZone\Service\PostalZoneWriter;
use App\Module\Zone\Service\ZoneVersionService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * "Neue Version anlegen" (Formular im Dashboard): sichert den aktuellen Zonenbestand mit einem "gültig bis".
 */
#[IsGranted(ZoneController::EDIT_ROLE)]
final class ZoneVersionController extends AbstractController
{
    #[Route('/zones/versions', name: 'app_zone_version_create', methods: ['POST'])]
    public function create(Request $request, ZoneVersionService $versions, PostalZoneWriter $postalZones, DistanceRefresher $distanceRefresher): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $input = trim((string) $request->request->get('validTo'));
        $validTo = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);
        if (false === $validTo || $validTo->format('Y-m-d') !== $input) {
            $this->addFlash('danger', 'Bitte ein gültiges Datum für die neue Version auswählen.');

            return $this->redirectToRoute('app_dashboard');
        }

        // Die Version friert die Entfernungen ein: auf noch offene hinweisen.
        $missing = $distanceRefresher->missing();
        try {
            $count = $versions->createVersion($validTo);
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('app_dashboard');
        }

        // Nach einer neuen Version beginnt die Bearbeitung in der PLZ-Zuordnung wieder mit "Daten holen".
        $cleared = $postalZones->clearAll();

        $this->addFlash('success', sprintf(
            'Neue Version gültig ab %s angelegt: %d PLZ-Bereiche kopiert, dazu die Aufschläge und internationalen Zonen.%s',
            $validTo->format('d.m.Y'),
            $count,
            $cleared > 0 ? sprintf(' Die PLZ-Zuordnung wurde geleert (%s Zeilen) – zum Bearbeiten dort wieder „Daten holen“.', number_format($cleared, 0, ',', '.')) : '',
        ));
        if ($missing > 0) {
            $this->addFlash('warning', sprintf('Beim Anlegen fehlten noch %s Entfernungen; sie fehlen auch in dieser Version. Sobald alle ermittelt sind, die Version am besten löschen und neu anlegen.', number_format($missing, 0, ',', '.')));
        }

        return $this->redirectToRoute('app_dashboard');
    }

    /**
     * Ersetzt den aktuellen Bestand (gültig bis leer) durch eine Kopie der gesicherten Version.
     */
    #[Route('/zones/versions/{validTo}/restore', name: 'app_zone_version_restore', requirements: ['validTo' => '\d{4}-\d{2}-\d{2}'], methods: ['POST'])]
    public function restore(Request $request, string $validTo, ZoneVersionService $versions, DistanceRefresher $distanceRefresher): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $validTo);
        if (false === $date || $date->format('Y-m-d') !== $validTo) {
            throw $this->createNotFoundException('Die Version wurde nicht gefunden.');
        }

        try {
            $result = $versions->restoreVersion($date);
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('app_dashboard');
        }

        $this->addFlash('success', sprintf(
            'Version gültig ab %s wiederhergestellt: %d aktuelle Einträge ersetzt durch %d Einträge aus der Version. %s',
            $date->format('d.m.Y'),
            $result['deleted'],
            $result['restored'],
            $result['partners'] > 0
                ? sprintf('Zurückgesetzt wurden auch %d Partner, %d Produkte und %d Hubs.', $result['partners'], $result['products'], $result['hubs'])
                : 'Diese Version enthält keine Partnerdaten – die Partner blieben unverändert.',
        ));
        // Gebiete und Partneradressen können wieder andere sein.
        if (null !== $hint = $distanceRefresher->afterChange()) {
            $this->addFlash('info', $hint);
        }

        return $this->redirectToRoute('app_dashboard');
    }

    /**
     * Löscht eine gesicherte Version. Der aktuelle Bestand (gültig bis leer) hat keine solche Adresse
     * und kann hier nicht gelöscht werden.
     */
    #[Route('/zones/versions/{validTo}/delete', name: 'app_zone_version_delete', requirements: ['validTo' => '\d{4}-\d{2}-\d{2}'], methods: ['POST'])]
    public function delete(Request $request, string $validTo, ZoneVersionService $versions): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $validTo);
        if (false === $date || $date->format('Y-m-d') !== $validTo) {
            throw $this->createNotFoundException('Die Version wurde nicht gefunden.');
        }

        try {
            $count = $versions->deleteVersion($date);
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());

            return $this->redirectToRoute('app_dashboard');
        }

        $this->addFlash('success', sprintf('Version gültig ab %s gelöscht: %d Einträge entfernt.', $date->format('d.m.Y'), $count));

        return $this->redirectToRoute('app_dashboard');
    }
}

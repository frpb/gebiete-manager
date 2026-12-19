<?php

namespace App\Module\PostalZone\Controller;

use App\Module\PostalZone\Service\PostalZoneMapEditor;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * PLZ-Zuordnung auf der Karte (Deutschland): alle Werte je PLZ ansehen (alle angemeldeten Benutzer) und für
 * eine Auswahl von PLZ ändern (ROLE_ZONE_EDIT). Geändert wird die PLZ-Zuordnung (Arbeitskopie), nicht die Zonen –
 * dorthin wie bisher mit "Daten schreiben".
 */
#[Route('/postal-zones/map')]
final class PostalZoneMapController extends AbstractController
{
    private const CSRF_ID = 'postal-zone-map';

    public function __construct(private readonly PostalZoneMapEditor $editor)
    {
    }

    #[IsGranted('ROLE_USER')]
    #[Route('', name: 'app_postal_zone_map', methods: ['GET'])]
    public function index(Connection $connection): Response
    {
        // Ohne geholte Daten gibt es nichts zu bearbeiten: zurück zur Liste (dort "Daten holen").
        $rowCount = (int) $connection->fetchOne('SELECT COUNT(*) FROM spzo_postal_zone WHERE pzo_cntcode = ?', [PostalZoneMapEditor::COUNTRY]);
        if (0 === $rowCount) {
            $this->addFlash('info', 'Die Karte steht zur Verfügung, sobald die PLZ-Zuordnung für Deutschland mit „Daten holen“ geladen ist.');

            return $this->redirectToRoute('app_postal_zone_index');
        }

        return $this->render('postal_zone/map.html.twig', [
            'canEdit' => $this->isGranted(PostalZoneController::EDIT_ROLE),
            'rowCount' => $rowCount,
            'areaCount' => (int) $connection->fetchOne('SELECT COUNT(*) FROM sgeo_postal_area WHERE gpa_cntcode = ?', [PostalZoneMapEditor::COUNTRY]),
        ]);
    }

    #[IsGranted('ROLE_USER')]
    #[Route('/data.json', name: 'app_postal_zone_map_data', methods: ['GET'])]
    public function data(): JsonResponse
    {
        return new JsonResponse($this->editor->data());
    }

    /** Werte für eine Auswahl von PLZ ändern: {postalCodes: [...], changes: {...}}. */
    #[IsGranted(PostalZoneController::EDIT_ROLE)]
    #[Route('/apply', name: 'app_postal_zone_map_apply', methods: ['POST'])]
    public function apply(Request $request): JsonResponse
    {
        return $this->handle($request, fn (array $payload): array => $this->editor->apply(
            (array) ($payload['postalCodes'] ?? []),
            (array) ($payload['changes'] ?? []),
        ));
    }

    /** Rückgängig / Wiederholen: {rows: [...]} aus der Antwort von apply bzw. restore. */
    #[IsGranted(PostalZoneController::EDIT_ROLE)]
    #[Route('/restore', name: 'app_postal_zone_map_restore', methods: ['POST'])]
    public function restore(Request $request): JsonResponse
    {
        return $this->handle($request, fn (array $payload): array => $this->editor->restore((array) ($payload['rows'] ?? [])));
    }

    /** @param callable(array<string, mixed>): array<string, mixed> $action */
    private function handle(Request $request, callable $action): JsonResponse
    {
        if (!$this->isCsrfTokenValid(self::CSRF_ID, (string) $request->headers->get('X-CSRF-Token'))) {
            return new JsonResponse(['error' => 'Die Seite ist abgelaufen. Bitte neu laden.'], Response::HTTP_FORBIDDEN);
        }
        try {
            $payload = json_decode($request->getContent(), true, 32, \JSON_THROW_ON_ERROR);

            return new JsonResponse($action(is_array($payload) ? $payload : []));
        } catch (\JsonException) {
            return new JsonResponse(['error' => 'Ungültige Anfrage.'], Response::HTTP_BAD_REQUEST);
        } catch (\DomainException $exception) {
            return new JsonResponse(['error' => $exception->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }
}

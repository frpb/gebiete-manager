<?php

namespace App\Module\InternationalZone\Controller;

use App\Module\InternationalZone\Entity\InternationalZone;
use App\Module\InternationalZone\Form\InternationalZoneFormType;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\Listing\PaginatedList;
use App\Module\Listing\ZipSearch;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Internationale Zonen: Ansehen für alle angemeldeten Benutzer (Schloss zu),
 * Bearbeiten nach Entsperren (?mode=edit) mit ROLE_ZONE_EDIT – wie die PLZ-Bereiche.
 * Gesicherte Versionen (gültig bis gesetzt, angelegt mit der Zonen-Version) lassen sich über ?version=JJJJ-MM-TT
 * ansehen, aber nicht bearbeiten.
 */
#[Route('/international-zones')]
final class InternationalZoneController extends AbstractListController
{
    public const EDIT_ROLE = 'ROLE_ZONE_EDIT';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ZoneVersionService $versionService,
    ) {
    }

    #[Route('', name: 'app_international_zone_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->renderList($request);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/new', name: 'app_international_zone_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $copySourceId = $request->query->getInt('copy');
        $copySource = $copySourceId > 0 ? $this->findCurrent($copySourceId) : null;
        if (null === $copySource && $copySourceId > 0 && $request->isMethod('GET')) {
            throw $this->createNotFoundException('Der Eintrag zum Kopieren wurde nicht gefunden.');
        }

        if (null !== $copySource) {
            $zone = $copySource->copy();
        } else {
            // Neue Zeile: Land aus dem Filter übernehmen.
            $zone = (new InternationalZone())->setCountryCode($this->resolveCountry($request));
        }

        $form = $this->createZoneForm($zone, $request);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($zone);
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Der Eintrag %s wurde angelegt.', $zone->getLabel()));

            return $this->redirectToZoneList($request, $zone);
        }

        return $this->renderList($request, $form, null, $copySource?->getId(), $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/edit', name: 'app_international_zone_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $zone = $this->findOrFail($id);
        $form = $this->createZoneForm($zone, $request);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Der Eintrag %s wurde gespeichert.', $zone->getLabel()));

            return $this->redirectToZoneList($request, $zone);
        }

        return $this->renderList($request, $form, $zone->getId(), null, $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/delete', name: 'app_international_zone_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $id): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Das Formular ist abgelaufen. Bitte erneut versuchen.');

            return $this->redirectToZoneList($request);
        }

        $zone = $this->findOrFail($id);
        $label = $zone->getLabel();
        $this->entityManager->remove($zone);
        $this->entityManager->flush();
        $this->addFlash('success', sprintf('Der Eintrag %s wurde gelöscht.', $label));

        return $this->redirectToZoneList($request);
    }

    /**
     * Das Formular postet an die aktuelle URL (inkl. Filter und ?copy=), sonst ginge es im Turbo-Frame
     * an die Listen-URL, die nur GET erlaubt.
     */
    private function createZoneForm(InternationalZone $zone, Request $request): FormInterface
    {
        return $this->createForm(InternationalZoneFormType::class, $zone, ['action' => $request->getRequestUri()]);
    }

    private function renderList(
        Request $request,
        ?FormInterface $form = null,
        ?int $editId = null,
        ?int $copySourceId = null,
        int $status = 200,
    ): Response {
        $zones = $this->paginateZones($request);
        $editMode = $this->isEditMode($request);
        $listParams = $this->listParams($request);

        $lockToggleParams = $listParams;
        if ($editMode) {
            unset($lockToggleParams['mode']);
        } else {
            $lockToggleParams['mode'] = 'edit';
        }

        // Formularzeile: anstelle der bearbeiteten Zeile, unter der kopierten Zeile oder oben.
        $formPosition = null;
        $formAnchorId = null;
        if (null !== $form) {
            $listedIds = array_map(static fn (InternationalZone $zone): ?int => $zone->getId(), $zones->getItems());
            if (null !== $editId && in_array($editId, $listedIds, true)) {
                [$formPosition, $formAnchorId] = ['edit', $editId];
            } elseif (null !== $copySourceId && in_array($copySourceId, $listedIds, true)) {
                [$formPosition, $formAnchorId] = ['copy', $copySourceId];
            } else {
                $formPosition = 'top';
            }
        }

        return $this->render('international_zone/index.html.twig', [
            'zones' => $zones,
            'form' => $form,
            'formPosition' => $formPosition,
            'formAnchorId' => $formAnchorId,
            'countries' => $this->findCountryCodes($request),
            'currentCountry' => $this->resolveCountry($request),
            'listParams' => $listParams,
            'editMode' => $editMode,
            'canEdit' => $this->isGranted(self::EDIT_ROLE),
            'lockToggleParams' => $lockToggleParams,
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => $this->resolveVersion($request),
        ], new Response(status: $status));
    }

    /**
     * @return PaginatedList<InternationalZone>
     */
    private function paginateZones(Request $request): PaginatedList
    {
        // Standardmäßig der aktuelle Stand (gültig bis leer), sonst die gewählte gesicherte Version (nur lesen).
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('z')
            ->from(InternationalZone::class, 'z');
        $this->whereVersion($queryBuilder, $this->resolveVersion($request));

        $country = $this->resolveCountry($request);
        if ('' !== $country) {
            $queryBuilder->andWhere('z.countryCode = :country')->setParameter('country', $country);
        }
        // PLZ-Suche: alle Bereiche, die die gesuchte PLZ bzw. den Bereich von–bis berühren.
        ZipSearch::apply($queryBuilder, $request);

        return $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'country' => 'z.countryCode',
                // PLZ unterschiedlicher Länge (z. B. RO sechsstellig) erst nach Länge, dann als Text.
                'zipFrom' => ['LENGTH(z.zipFrom)', 'z.zipFrom'],
                'zipTo' => ['LENGTH(z.zipTo)', 'z.zipTo'],
                'zone' => 'z.zone',
            ],
            defaultSort: 'country',
            tiebreakers: ['LENGTH(z.zipFrom)', 'z.zipFrom', 'z.zipTo', 'z.id'],
            defaultPerPage: 50,
        ), $request, 'app_international_zone_index', $this->filterParams($request));
    }

    /**
     * Nach dem Speichern bleiben Filter, Sortierung und Seite erhalten. Passt die gespeicherte Zeile nicht
     * mehr zum Filter (anderes Land), wechselt der Filter, damit sie sichtbar ist.
     */
    private function redirectToZoneList(Request $request, ?InternationalZone $saved = null): RedirectResponse
    {
        $params = $this->listParams($request);
        if (null !== $saved && isset($params['country']) && $params['country'] !== $saved->getCountryCode()) {
            $params['country'] = $saved->getCountryCode();
            unset($params['page']);
        }

        return $this->redirectToRoute('app_international_zone_index', $params);
    }

    /**
     * @return array<string, string>
     */
    private function listParams(Request $request): array
    {
        return array_merge($this->filterParams($request), $this->listQuery($request));
    }

    /**
     * @return array<string, string>
     */
    private function filterParams(Request $request): array
    {
        return array_filter([
            'country' => $this->resolveCountry($request),
            'version' => $this->resolveVersion($request)?->format('Y-m-d'),
            ZipSearch::PARAM => ZipSearch::param($request),
            'mode' => $this->isEditMode($request) ? 'edit' : null,
        ], static fn (?string $value): bool => null !== $value && '' !== $value);
    }

    /** Land aus ?country= (zwei Buchstaben), sonst '' = alle Länder. */
    private function resolveCountry(Request $request): string
    {
        $code = strtoupper(trim((string) $request->query->get('country', '')));

        return 1 === preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
    }

    /**
     * @return list<string>
     */
    private function findCountryCodes(Request $request): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('DISTINCT z.countryCode')
            ->from(InternationalZone::class, 'z')
            ->orderBy('z.countryCode');
        $this->whereVersion($queryBuilder, $this->resolveVersion($request));

        return array_column($queryBuilder->getQuery()->getScalarResult(), 'countryCode');
    }

    private function whereVersion(QueryBuilder $queryBuilder, ?\DateTimeImmutable $version): void
    {
        if (null === $version) {
            $queryBuilder->andWhere('z.validTo IS NULL');
        } else {
            $queryBuilder->andWhere('z.validTo = :version')->setParameter('version', $version, 'date_immutable');
        }
    }

    /** Version aus ?version=JJJJ-MM-TT – nur wenn es eine gesicherte Zonen-Version mit diesem Datum gibt. */
    private function resolveVersion(Request $request): ?\DateTimeImmutable
    {
        $input = trim((string) $request->query->get('version', ''));
        if ('' === $input) {
            return null;
        }
        $version = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);

        return false !== $version && $version->format('Y-m-d') === $input && $this->versionService->versionExists($version) ? $version : null;
    }

    /**
     * Bearbeiten-Modus (Schloss offen): nur mit ROLE_ZONE_EDIT; Bearbeiten/Anlegen sind immer entsperrt.
     * Gesicherte Versionen sind nur zum Ansehen.
     */
    private function isEditMode(Request $request): bool
    {
        if (!$this->isGranted(self::EDIT_ROLE) || null !== $this->resolveVersion($request)) {
            return false;
        }

        return 'app_international_zone_index' !== $request->attributes->get('_route') || 'edit' === $request->query->get('mode');
    }

    /** Eintrag im aktuellen Stand; Einträge gesicherter Versionen gelten als nicht vorhanden. */
    private function findCurrent(int $id): ?InternationalZone
    {
        $zone = $this->entityManager->find(InternationalZone::class, $id);

        return null !== $zone && null === $zone->getValidTo() ? $zone : null;
    }

    private function findOrFail(int $id): InternationalZone
    {
        return $this->findCurrent($id) ?? throw $this->createNotFoundException('Der Eintrag wurde nicht gefunden.');
    }
}

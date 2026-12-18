<?php

namespace App\Module\Surcharge\Controller;

use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\Listing\PaginatedList;
use App\Module\Surcharge\Entity\Surcharge;
use App\Module\Surcharge\Form\SurchargeFormType;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Aufschläge: Ansehen für alle angemeldeten Benutzer (Schloss zu),
 * Bearbeiten nach Entsperren (?mode=edit) mit ROLE_ZONE_EDIT – wie die internationalen Zonen.
 * Gesicherte Versionen (gültig bis gesetzt, angelegt mit der Zonen-Version) lassen sich über ?version=JJJJ-MM-TT
 * ansehen, aber nicht bearbeiten.
 */
#[Route('/surcharges')]
final class SurchargeController extends AbstractListController
{
    public const EDIT_ROLE = 'ROLE_ZONE_EDIT';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ZoneVersionService $versionService,
    ) {
    }

    #[Route('', name: 'app_surcharge_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->renderList($request);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/new', name: 'app_surcharge_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $copySourceId = $request->query->getInt('copy');
        $copySource = $copySourceId > 0 ? $this->findCurrent($copySourceId) : null;
        if (null === $copySource && $copySourceId > 0 && $request->isMethod('GET')) {
            throw $this->createNotFoundException('Der Eintrag zum Kopieren wurde nicht gefunden.');
        }

        $surcharge = $copySource?->copy() ?? (new Surcharge())
            ->setCountryCode($this->resolveCountry($request))
            ->setLabel($this->resolveLabel($request));

        $form = $this->createSurchargeForm($surcharge, $request);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($surcharge);
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Der Aufschlag %s wurde angelegt.', $surcharge->getDisplayName()));

            return $this->redirectToList('app_surcharge_index', $request, $this->filterParams($request));
        }

        return $this->renderList($request, $form, null, $copySource?->getId(), $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/edit', name: 'app_surcharge_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $surcharge = $this->findOrFail($id);
        $form = $this->createSurchargeForm($surcharge, $request);
        $form->handleRequest($request);
        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Der Aufschlag %s wurde gespeichert.', $surcharge->getDisplayName()));

            return $this->redirectToList('app_surcharge_index', $request, $this->filterParams($request));
        }

        return $this->renderList($request, $form, $surcharge->getId(), null, $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/delete', name: 'app_surcharge_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $id): RedirectResponse
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Das Formular ist abgelaufen. Bitte erneut versuchen.');
        } else {
            $surcharge = $this->findOrFail($id);
            $name = $surcharge->getDisplayName();
            $this->entityManager->remove($surcharge);
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('Der Aufschlag %s wurde gelöscht.', $name));
        }

        return $this->redirectToList('app_surcharge_index', $request, $this->filterParams($request));
    }

    /** Das Formular postet an die aktuelle URL (inkl. Filter und ?copy=). */
    private function createSurchargeForm(Surcharge $surcharge, Request $request): FormInterface
    {
        return $this->createForm(SurchargeFormType::class, $surcharge, ['action' => $request->getRequestUri()]);
    }

    private function renderList(
        Request $request,
        ?FormInterface $form = null,
        ?int $editId = null,
        ?int $copySourceId = null,
        int $status = 200,
    ): Response {
        $surcharges = $this->paginateSurcharges($request);
        $editMode = $this->isEditMode($request);
        $listParams = array_merge($this->filterParams($request), $this->listQuery($request));

        $lockToggleParams = $listParams;
        if ($editMode) {
            unset($lockToggleParams['mode']);
        } else {
            $lockToggleParams['mode'] = 'edit';
        }

        $formPosition = null;
        $formAnchorId = null;
        if (null !== $form) {
            $listedIds = array_map(static fn (Surcharge $s): ?int => $s->getId(), $surcharges->getItems());
            if (null !== $editId && in_array($editId, $listedIds, true)) {
                [$formPosition, $formAnchorId] = ['edit', $editId];
            } elseif (null !== $copySourceId && in_array($copySourceId, $listedIds, true)) {
                [$formPosition, $formAnchorId] = ['copy', $copySourceId];
            } else {
                $formPosition = 'top';
            }
        }

        return $this->render('surcharge/index.html.twig', [
            'surcharges' => $surcharges,
            'form' => $form,
            'formPosition' => $formPosition,
            'formAnchorId' => $formAnchorId,
            'countries' => $this->findDistinct('countryCode', $request),
            'labels' => $this->findDistinct('label', $request),
            'currentCountry' => $this->resolveCountry($request),
            'currentLabel' => $this->resolveLabel($request),
            'listParams' => $listParams,
            'editMode' => $editMode,
            'canEdit' => $this->isGranted(self::EDIT_ROLE),
            'lockToggleParams' => $lockToggleParams,
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => $this->resolveVersion($request),
        ], new Response(status: $status));
    }

    /**
     * @return PaginatedList<Surcharge>
     */
    private function paginateSurcharges(Request $request): PaginatedList
    {
        // Standardmäßig der aktuelle Stand (gültig bis leer), sonst die gewählte gesicherte Version (nur lesen).
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('s')->from(Surcharge::class, 's');
        $this->whereVersion($queryBuilder, $this->resolveVersion($request));
        if ('' !== $country = $this->resolveCountry($request)) {
            $queryBuilder->andWhere('s.countryCode = :country')->setParameter('country', $country);
        }
        if ('' !== $label = $this->resolveLabel($request)) {
            $queryBuilder->andWhere('s.label = :label')->setParameter('label', $label);
        }

        return $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'country' => 's.countryCode',
                'postalCode' => 's.postalCode',
                'postalCodeTo' => 's.postalCodeTo',
                'type' => 's.type',
                'value' => 's.value',
                'label' => 's.label',
            ],
            defaultSort: 'country',
            tiebreakers: ['s.postalCode', 's.label', 's.id'],
            defaultPerPage: 50,
        ), $request, 'app_surcharge_index', $this->filterParams($request));
    }

    /**
     * @return array<string, string>
     */
    private function filterParams(Request $request): array
    {
        return array_filter([
            'country' => $this->resolveCountry($request),
            'label' => $this->resolveLabel($request),
            'version' => $this->resolveVersion($request)?->format('Y-m-d'),
            'mode' => $this->isEditMode($request) ? 'edit' : null,
        ], static fn (?string $value): bool => null !== $value && '' !== $value);
    }

    private function resolveCountry(Request $request): string
    {
        $code = strtoupper(trim((string) $request->query->get('country', '')));

        return 1 === preg_match('/^[A-Z]{2}$/', $code) ? $code : '';
    }

    private function resolveLabel(Request $request): string
    {
        return mb_substr(trim((string) $request->query->get('label', '')), 0, 50);
    }

    /**
     * @return list<string>
     */
    private function findDistinct(string $field, Request $request): array
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()->select('DISTINCT s.'.$field.' AS v')->from(Surcharge::class, 's')->orderBy('v');
        $this->whereVersion($queryBuilder, $this->resolveVersion($request));

        return array_column($queryBuilder->getQuery()->getScalarResult(), 'v');
    }

    private function whereVersion(QueryBuilder $queryBuilder, ?\DateTimeImmutable $version): void
    {
        if (null === $version) {
            $queryBuilder->andWhere('s.validTo IS NULL');
        } else {
            $queryBuilder->andWhere('s.validTo = :version')->setParameter('version', $version, 'date_immutable');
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

    private function isEditMode(Request $request): bool
    {
        // Gesicherte Versionen sind nur zum Ansehen.
        if (!$this->isGranted(self::EDIT_ROLE) || null !== $this->resolveVersion($request)) {
            return false;
        }

        return 'app_surcharge_index' !== $request->attributes->get('_route') || 'edit' === $request->query->get('mode');
    }

    /** Aufschlag im aktuellen Stand; Einträge gesicherter Versionen gelten als nicht vorhanden. */
    private function findCurrent(int $id): ?Surcharge
    {
        $surcharge = $this->entityManager->find(Surcharge::class, $id);

        return null !== $surcharge && null === $surcharge->getValidTo() ? $surcharge : null;
    }

    private function findOrFail(int $id): Surcharge
    {
        return $this->findCurrent($id) ?? throw $this->createNotFoundException('Der Aufschlag wurde nicht gefunden.');
    }
}

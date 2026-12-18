<?php

namespace App\Module\Hub\Controller;

use App\Module\Hub\Entity\Hub;
use App\Module\Hub\Form\HubFormType;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\Partner\Entity\Partner;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Pflege der Hubs (ZUB, MUB, NUB, SUB …). Welche Partner teilnehmen, wird in der Partnerliste angehakt.
 */
#[IsGranted('ROLE_ZONE_EDIT')]
#[Route('/hubs')]
final class HubController extends AbstractListController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ZoneVersionService $versionService,
    ) {
    }

    #[Route('', name: 'app_hub_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Gesicherte Version: Hubs so, wie sie beim Anlegen der Version waren (nur lesen).
        $version = $this->versionService->resolveVersionParameter($request->query->get('version'));
        if (null !== $version) {
            $hubs = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT v.hve_code AS code, v.hve_name AS name, v.hve_sort AS sort, v.hve_lat AS lat, v.hve_lng AS lng,
                        (SELECT COUNT(*) FROM srel_partner_version p WHERE p.pve_valid_to = v.hve_valid_to AND FIND_IN_SET(v.hve_code, p.pve_hubs)) AS partnerCount
                 FROM shub_hub_version v WHERE v.hve_valid_to = ? ORDER BY v.hve_sort, v.hve_code',
                [$version->format('Y-m-d')],
            );

            return $this->render('hub/version.html.twig', [
                'hubs' => $hubs,
                'versions' => $this->versionService->listVersions(),
                'currentVersion' => $version,
            ]);
        }

        // Anzahl teilnehmender Partner je Hub.
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('h AS hub')
            ->addSelect('(SELECT COUNT(p.id) FROM '.Partner::class.' p JOIN p.hubs ph WHERE ph = h) AS partnerCount')
            ->from(Hub::class, 'h');

        $rows = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'sort' => 'h.sortOrder',
                'code' => 'h.code',
                'name' => 'h.name',
                'partners' => 'partnerCount',
            ],
            defaultSort: 'sort',
            tiebreakers: ['h.code'],
        ), $request, 'app_hub_index');

        return $this->render('hub/index.html.twig', [
            'rows' => $rows,
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => null,
        ]);
    }

    #[Route('/new', name: 'app_hub_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $hub = new Hub();
        $form = $this->createForm(HubFormType::class, $hub);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($hub);
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Der Hub %s wurde angelegt.', $hub->getLabel()));

            return $this->redirectToList('app_hub_index', $request);
        }

        return $this->render('hub/form.html.twig', [
            'form' => $form,
            'hub' => null,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{code}/edit', name: 'app_hub_edit', requirements: ['code' => '[A-Z0-9]{1,5}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $code): Response
    {
        $hub = $this->findHubOrFail($code);
        $form = $this->createForm(HubFormType::class, $hub, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Der Hub %s wurde gespeichert.', $hub->getLabel()));

            return $this->redirectToList('app_hub_index', $request);
        }

        return $this->render('hub/form.html.twig', [
            'form' => $form,
            'hub' => $hub,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    /**
     * Löscht den Hub; die Teilnahme der Partner an diesem Hub entfällt dabei (Bestätigung nennt die Anzahl).
     */
    #[Route('/{code}/delete', name: 'app_hub_delete', requirements: ['code' => '[A-Z0-9]{1,5}'], methods: ['POST'])]
    public function delete(Request $request, string $code): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $hub = $this->findHubOrFail($code);
        $label = $hub->getLabel();
        // Teilnahmen ausdrücklich entfernen (zusätzlich zu ON DELETE CASCADE in der Datenbank).
        $this->entityManager->getConnection()->executeStatement('DELETE FROM srel_partner_hub WHERE rph_hubcode = ?', [$hub->getCode()]);
        $this->entityManager->remove($hub);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Der Hub %s wurde gelöscht.', $label));

        return $this->redirectToList('app_hub_index', $request);
    }

    private function findHubOrFail(string $code): Hub
    {
        return $this->entityManager->find(Hub::class, $code) ?? throw $this->createNotFoundException('Der Hub wurde nicht gefunden.');
    }
}

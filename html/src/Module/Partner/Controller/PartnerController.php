<?php

namespace App\Module\Partner\Controller;

use App\Module\Address\Entity\Address;
use App\Module\Country\Repository\CountryRepository;
use App\Module\Hub\Entity\Hub;
use App\Module\Hub\Repository\HubRepository;
use App\Module\Partner\Entity\Partner;
use App\Module\Partner\Form\PartnerFormType;
use App\Module\PostalZone\Service\DistanceRefresher;
use App\Module\Product\Entity\Product;
use App\Module\Product\Repository\ProductRepository;
use App\Module\Zone\Entity\Zone;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\ORM\EntityManagerInterface;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ZONE_EDIT')]
#[Route('/partners')]
final class PartnerController extends AbstractListController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ZoneVersionService $versionService,
        private readonly DistanceRefresher $distanceRefresher,
    ) {
    }

    #[Route('', name: 'app_partner_index', methods: ['GET'])]
    public function index(Request $request, HubRepository $hubRepository, ProductRepository $productRepository): Response
    {
        // Gesicherte Version: Partner so, wie sie beim Anlegen der Version waren (nur lesen).
        $version = $this->versionService->resolveVersionParameter($request->query->get('version'));
        if (null !== $version) {
            return $this->renderVersion($version, $hubRepository);
        }

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('p', 'b', 'bc', 'd', 'dc')
            ->from(Partner::class, 'p')
            ->join('p.billingAddress', 'b')
            ->join('b.country', 'bc')
            ->leftJoin('p.deliveryAddress', 'd')
            ->leftJoin('d.country', 'dc')
            // Sortierung "Adresse": Lieferadresse, sonst Rechnungsadresse (COALESCE ist im ORDER BY nicht erlaubt).
            ->addSelect('COALESCE(dc.code, bc.code) AS HIDDEN addressCountry', 'COALESCE(d.postcode, b.postcode) AS HIDDEN addressPostcode', 'COALESCE(d.location, b.location) AS HIDDEN addressLocation');

        // Suche: Relid, Kürzel, Name oder Ort/PLZ der Adressen.
        $search = trim((string) $request->query->get('q', ''));
        if ('' !== $search) {
            $queryBuilder
                ->andWhere($queryBuilder->expr()->orX(
                    'p.shortName LIKE :search', 'p.name LIKE :search',
                    'b.location LIKE :search', 'b.postcode LIKE :searchStart', 'd.location LIKE :search', 'd.postcode LIKE :searchStart',
                    ctype_digit($search) ? 'p.relId = :searchId' : '1 = 0',
                ))
                ->setParameter('search', '%'.addcslashes($search, '%_\\').'%')
                ->setParameter('searchStart', addcslashes($search, '%_\\').'%');
            if (ctype_digit($search)) {
                $queryBuilder->setParameter('searchId', (int) $search);
            }
        }

        $partners = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'active' => 'p.active',
                'relid' => 'p.relId',
                'short' => 'p.shortName',
                'name' => 'p.name',
                // Angezeigt wird die Lieferadresse, sonst die Rechnungsadresse.
                'address' => ['addressCountry', 'addressPostcode', 'addressLocation'],
            ],
            defaultSort: 'active',
            defaultDir: 'desc',
            tiebreakers: ['p.name', 'p.id'],
        ), $request, 'app_partner_index', self::searchParams($request));

        return $this->render('partner/index.html.twig', [
            'partners' => $partners,
            // Hub-Spalten in gepflegter Reihenfolge und Teilnahme der Partner dieser Seite (eine Abfrage).
            'hubs' => $hubRepository->findAllOrdered(),
            'partnerHubs' => $this->findHubCodes($partners->getItems()),
            // Produkt-Spalten: Haken = Produktausschluss, per Klick sofort gespeichert.
            // Nur aktive Produkte; Ausschlüsse deaktivierter Produkte bleiben gespeichert, werden aber nicht gezeigt.
            'products' => array_values(array_filter($productRepository->findAllOrdered(), static fn (Product $product): bool => $product->isActive())),
            'partnerExcludedProducts' => $this->findExcludedProductCodes($partners->getItems()),
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => null,
            'search' => $search,
        ]);
    }

    /**
     * Partnerliste einer gesicherten Version aus srel_partner_version (eingefroren beim Anlegen der Version).
     */
    private function renderVersion(\DateTimeImmutable $version, HubRepository $hubRepository): Response
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT * FROM srel_partner_version WHERE pve_valid_to = ? ORDER BY pve_active DESC, pve_name, pve_rel_id',
            [$version->format('Y-m-d')],
        );
        $partners = array_map(static fn (array $row): array => [
            'active' => (bool) $row['pve_active'],
            'relId' => (int) $row['pve_relid'],
            'shortName' => $row['pve_bez'],
            'name' => (string) $row['pve_name'],
            'phone' => $row['pve_fon'],
            'vatId' => $row['pve_ustid'],
            'billing' => self::addressLine($row, 'billing'),
            'delivery' => null !== $row['pve_delivery_street'] ? self::addressLine($row, 'delivery') : null,
            'hubs' => array_values(array_filter(explode(',', (string) $row['pve_hubs']))),
            'excluded' => array_values(array_filter(explode(',', (string) $row['pve_excluded_products']))),
        ], $rows);

        // Hub-Spalten wie in der Version (shub_hub_version); ältere Versionen ohne Hub-Kopie: aktuelle Hubs.
        $hubs = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT hve_code AS code, hve_name AS name FROM shub_hub_version WHERE hve_valid_to = ? ORDER BY hve_sort, hve_code',
            [$version->format('Y-m-d')],
        );

        return $this->render('partner/version.html.twig', [
            'partners' => $partners,
            'hubs' => [] !== $hubs ? $hubs : $hubRepository->findAllOrdered(),
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => $version,
        ]);
    }

    /** Adresse einzeilig aus den Spalten der Partner-Kopie: [Name, ] Straße, PLZ Ort, Land. */
    private static function addressLine(array $row, string $prefix): string
    {
        $place = trim(($row['pve_'.$prefix.'_postcode'] ?? '').' '.($row['pve_'.$prefix.'_location'] ?? ''));

        return implode(', ', array_filter([
            $row['pve_'.$prefix.'_name'] ?? null,
            $row['pve_'.$prefix.'_street'] ?? null,
            '' !== $place ? $place : null,
            $row['pve_'.$prefix.'_cntcode'] ?? null,
        ], static fn ($value): bool => null !== $value && '' !== $value));
    }

    /**
     * Haken in der Partnerliste: Teilnahme am Hub setzen (member=1) oder entfernen (ohne member).
     * Antwortet mit der neu gezeichneten Zelle (turbo-frame), die Seite bleibt stehen.
     */
    #[Route('/{id}/hubs/{code}', name: 'app_partner_hub', requirements: ['id' => '\d+', 'code' => '[A-Z0-9]{1,5}'], methods: ['GET', 'POST'])]
    public function hub(Request $request, int $id, string $code): Response
    {
        $partner = $this->findPartnerOrFail($id);
        $hub = $this->entityManager->find(Hub::class, $code) ?? throw $this->createNotFoundException('Der Hub wurde nicht gefunden.');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
            }
            $request->request->has('member') ? $partner->addHub($hub) : $partner->removeHub($hub);
            $this->entityManager->flush();

            // Nach POST umleiten (Turbo erwartet das); die GET-Antwort liefert die aktualisierte Zelle.
            return $this->redirectToRoute('app_partner_hub', ['id' => $id, 'code' => $code], Response::HTTP_SEE_OTHER);
        }

        return $this->render('partner/_hub_cell.html.twig', [
            'partner' => $partner,
            'hub' => $hub,
            'member' => $partner->hasHub($hub),
        ]);
    }

    /**
     * Haken in der Partnerliste: Produkt ausschließen (excluded=1) oder wieder zulassen (ohne excluded).
     * Antwortet mit der neu gezeichneten Zelle (turbo-frame), die Seite bleibt stehen.
     */
    #[Route('/{id}/products/{code}', name: 'app_partner_product', requirements: ['id' => '\d+', 'code' => '[A-Za-z0-9_-]{1,10}'], methods: ['GET', 'POST'])]
    public function product(Request $request, int $id, string $code): Response
    {
        $partner = $this->findPartnerOrFail($id);
        $product = $this->entityManager->find(Product::class, $code) ?? throw $this->createNotFoundException('Das Produkt wurde nicht gefunden.');

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
                throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
            }
            $request->request->has('excluded') ? $partner->addExcludedProduct($product) : $partner->removeExcludedProduct($product);
            $this->entityManager->flush();

            return $this->redirectToRoute('app_partner_product', ['id' => $id, 'code' => $code], Response::HTTP_SEE_OTHER);
        }

        return $this->render('partner/_product_cell.html.twig', [
            'partner' => $partner,
            'product' => $product,
            'excluded' => $partner->getExcludedProducts()->contains($product),
        ]);
    }

    /**
     * @param list<Partner> $partners
     *
     * @return array<int, list<string>> Partner-ID => Hub-Kürzel
     */
    private function findHubCodes(array $partners): array
    {
        return $this->findRelatedCodes($partners, 'hubs');
    }

    /**
     * @param list<Partner> $partners
     *
     * @return array<int, list<string>> Partner-ID => ausgeschlossene Produktcodes (gepflegte Reihenfolge)
     */
    private function findExcludedProductCodes(array $partners): array
    {
        return $this->findRelatedCodes($partners, 'excludedProducts');
    }

    /**
     * Codes einer Zuordnung (hubs / excludedProducts) für die Partner einer Seite in einer Abfrage.
     *
     * @param list<Partner> $partners
     *
     * @return array<int, list<string>>
     */
    private function findRelatedCodes(array $partners, string $association): array
    {
        $ids = array_map(static fn (Partner $partner): ?int => $partner->getId(), $partners);
        if ([] === $ids) {
            return [];
        }

        $rows = $this->entityManager->createQueryBuilder()
            ->select('p.id AS partnerId', 'x.code AS code')
            ->from(Partner::class, 'p')
            ->join('p.'.$association, 'x')
            ->where('p.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->orderBy('x.sortOrder')
            ->addOrderBy('x.code')
            ->getQuery()
            ->getArrayResult();

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row['partnerId']][] = (string) $row['code'];
        }

        return $map;
    }

    #[Route('/new', name: 'app_partner_new', methods: ['GET', 'POST'])]
    public function new(Request $request, CountryRepository $countryRepository): Response
    {
        $partner = new Partner();
        $partner->setBillingAddress((new Address())->setCountry($countryRepository->findDefault()));

        $form = $this->createForm(PartnerFormType::class, $partner);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($partner);
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Der Partner %s wurde angelegt.', $partner->getLabel()));

            return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
        }

        return $this->render('partner/form.html.twig', [
            'form' => $form,
            'partner' => null,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/edit', name: 'app_partner_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $partner = $this->findPartnerOrFail($id);
        $origin = self::distanceOrigin($partner);
        $form = $this->createForm(PartnerFormType::class, $partner);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Der Partner %s wurde gespeichert.', $partner->getLabel()));
            // Anderer Abgangsort (Land/PLZ): Entfernungen löschen und neu ermitteln.
            if ($origin !== self::distanceOrigin($partner) && null !== $hint = $this->distanceRefresher->afterChange()) {
                $this->addFlash('info', $hint);
            }

            return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
        }

        return $this->render('partner/form.html.twig', [
            'form' => $form,
            'partner' => $partner,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{id}/toggle-active', name: 'app_partner_toggle_active', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function toggleActive(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $partner = $this->findPartnerOrFail($id);
        $partner->setActive(!$partner->isActive());
        $this->entityManager->flush();

        $this->addFlash('success', sprintf(
            'Der Partner %s wurde %s.',
            $partner->getLabel(),
            $partner->isActive() ? 'aktiviert' : 'deaktiviert',
        ));

        return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
    }

    #[Route('/{id}/delete', name: 'app_partner_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $partner = $this->findPartnerOrFail($id);
        $label = $partner->getLabel();

        // Zonen verweisen fest auf den Partner (zon_relid): solange er dort steht, nicht löschbar.
        $zoneCount = $this->entityManager->getRepository(Zone::class)->count(['partner' => $partner]);
        if ($zoneCount > 0) {
            $this->addFlash('danger', sprintf('Der Partner %s ist noch %d Zone(n) zugeordnet (auch in gesicherten Versionen) und kann nicht gelöscht werden. Er kann stattdessen deaktiviert werden.', $label, $zoneCount));

            return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
        }
        // Ebenso die PLZ-Zuordnung (Verteilergebiet Zustellung/Abholung).
        $postalZoneCount = (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM spzo_postal_zone WHERE pzo_delivery_relid = ? OR pzo_pickup_relid = ?',
            [$partner->getId(), $partner->getId()],
        );
        if ($postalZoneCount > 0) {
            $this->addFlash('danger', sprintf('Der Partner %s steht noch in %d Zeile(n) der PLZ-Zuordnung und kann nicht gelöscht werden. Er kann stattdessen deaktiviert werden.', $label, $postalZoneCount));

            return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
        }

        // Ebenso Partner-Aufschläge (auch in gesicherten Versionen).
        $surchargeCount = (int) $this->entityManager->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM ssur_surcharge WHERE sur_relid = ?',
            [$partner->getId()],
        );
        if ($surchargeCount > 0) {
            $this->addFlash('danger', sprintf('Für den Partner %s gibt es noch %d Aufschlag/Aufschläge (auch in gesicherten Versionen); er kann nicht gelöscht werden. Er kann stattdessen deaktiviert werden.', $label, $surchargeCount));

            return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
        }

        $this->entityManager->remove($partner);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Der Partner %s wurde gelöscht.', $label));

        return $this->redirectToList('app_partner_index', $request, self::searchParams($request));
    }

    /** @return array<string, string> Suchbegriff als Listen-Parameter (bleibt beim Blättern, Sortieren und nach Aktionen). */
    private static function searchParams(Request $request): array
    {
        $search = trim((string) $request->query->get('q', ''));

        return '' === $search ? [] : ['q' => $search];
    }

    /** Abgangsort für die Entfernungen: Land und PLZ der Lieferanschrift, sonst der Rechnungsanschrift. */
    private static function distanceOrigin(Partner $partner): string
    {
        $address = $partner->getDeliveryAddress() ?? $partner->getBillingAddress();

        return $address?->getCountry()?->getCode().'|'.$address?->getPostcode();
    }

    private function findPartnerOrFail(int $id): Partner
    {
        $partner = $this->entityManager->find(Partner::class, $id);
        if (null === $partner) {
            throw $this->createNotFoundException('Der Partner wurde nicht gefunden.');
        }

        return $partner;
    }
}

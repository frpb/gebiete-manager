<?php

namespace App\Module\PostalZone\Controller;

use App\Module\PostalCode\Search\PostalCodeRangeFilter;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\Listing\PaginatedList;
use App\Module\Partner\Entity\Partner;
use App\Module\PostalZone\Entity\PostalZone;
use App\Module\PostalZone\Form\PostalZoneFormType;
use App\Module\PostalZone\Service\PostalZoneTakeover;
use App\Module\PostalZone\Service\PostalZoneWriter;
use App\Module\Product\Entity\Product;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * PLZ-Zuordnung: Werte der Zonentypen je Land / PLZ / Ort.
 * Ansehen für alle angemeldeten Benutzer; Bearbeiten (Doppelklick auf die Zeile) und
 * "Aus Zonen übernehmen" nur mit ROLE_ZONE_EDIT.
 */
#[Route('/postal-zones')]
final class PostalZoneController extends AbstractListController
{
    public const EDIT_ROLE = 'ROLE_ZONE_EDIT';

    /** Filter "Anzeigen": Schlüssel => Bezeichnung. */
    private const SHOW_FILTERS = [
        'no-delivery-partner' => 'Ohne Verteilergebiet Zustellung',
        'no-pickup-partner' => 'Ohne Verteilergebiet Abholung',
        'no-delivery-hours' => 'Ohne Laufzeit Zustellung',
        'no-pickup-hours' => 'Ohne Laufzeit Abholung',
        'products' => 'Mit Produktausschluss',
        'edited' => 'Von Hand geändert',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PostalZoneTakeover $takeover,
        private readonly PostalZoneWriter $writer,
    ) {
    }

    #[IsGranted('ROLE_USER')]
    #[Route('', name: 'app_postal_zone_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->renderList($request);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/edit', name: 'app_postal_zone_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $zone = $this->entityManager->find(PostalZone::class, $id) ?? throw $this->createNotFoundException('Der Eintrag wurde nicht gefunden.');
        $form = $this->createForm(PostalZoneFormType::class, $zone, ['action' => $request->getRequestUri()]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();
            $this->addFlash('success', sprintf('%s wurde gespeichert.', $zone->getLabel()));

            return $this->redirectToRoute('app_postal_zone_index', $this->listParams($request));
        }

        return $this->renderList($request, $form, $zone->getId(), $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/take-over', name: 'app_postal_zone_take_over', methods: ['POST'])]
    public function takeOver(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-take-over', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        // Geholt wird immer aus dem aktuellen Zonenbestand (gültig bis leer).
        $country = strtoupper(trim((string) $request->request->get('country', '')));

        try {
            $result = $this->takeover->takeOver('' === $country ? null : $country);
            $this->addFlash('success', sprintf(
                '%s Zeilen für %s aus den aktuellen Zonen übernommen (vorher %s). Mit Verteilergebiet Zustellung: %s, mit Laufzeit Zustellung: %s, mit Produktausschluss: %s.%s',
                number_format($result['rows'], 0, ',', '.'),
                implode(', ', $result['countries']),
                number_format($result['deleted'], 0, ',', '.'),
                number_format($result['filled'][PostalZoneTakeover::TYPE_DELIVERY_PARTNER], 0, ',', '.'),
                number_format($result['filled'][PostalZoneTakeover::TYPE_DELIVERY_HOURS], 0, ',', '.'),
                number_format($result['filled'][PostalZoneTakeover::TYPE_PRODUCTS], 0, ',', '.'),
                array_sum($result['ambiguous']) > 0 ? sprintf(' %d PLZ lagen in überlappenden Zonen mit unterschiedlichen Werten (es gilt der engste Bereich).', array_sum($result['ambiguous'])) : '',
            ));
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_postal_zone_index', array_filter(['country' => $country]));
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/write', name: 'app_postal_zone_write', methods: ['POST'])]
    public function write(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-write', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $country = strtoupper(trim((string) $request->request->get('country', '')));
        $types = array_map('strval', $request->request->all('types'));

        try {
            $result = $this->writer->write($country, $types);
            $lines = [];
            $conflicts = 0;
            foreach ($result as $type => $counts) {
                $lines[] = sprintf('%s: %s Zonen (vorher %s)', PostalZoneWriter::TYPES[$type], number_format($counts['created'], 0, ',', '.'), number_format($counts['deleted'], 0, ',', '.'));
                $conflicts += count($counts['conflicts']);
            }
            $this->addFlash('success', sprintf('Aktuelle Zonen für %s geschrieben. %s.', $country, implode('; ', $lines)));
            if ($conflicts > 0) {
                $examples = [];
                foreach ($result as $type => $counts) {
                    if ([] !== $counts['conflicts']) {
                        $examples[] = sprintf('%s: %s%s', PostalZoneWriter::TYPES[$type], implode(', ', array_slice($counts['conflicts'], 0, 10)), count($counts['conflicts']) > 10 ? ' …' : '');
                    }
                }
                $this->addFlash('warning', sprintf('Bei %d PLZ haben die Orte unterschiedliche Werte; geschrieben wurde der Wert der meisten Orte. %s', $conflicts, implode(' | ', $examples)));
            }
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_postal_zone_index', array_filter(['country' => $country]));
    }

    private function renderList(Request $request, ?FormInterface $form = null, ?int $editId = null, int $status = 200): Response
    {
        $countries = $this->countriesWithData();
        $rows = $this->paginateRows($request, $countries);
        $canEdit = $this->isGranted(self::EDIT_ROLE);

        return $this->render('postal_zone/index.html.twig', [
            'rows' => $rows,
            'form' => $form,
            'editId' => $editId,
            'search' => $this->search($request),
            'countries' => $countries,
            'currentCountry' => $this->countryFilter($request, $countries),
            'showFilters' => self::SHOW_FILTERS,
            'currentShow' => $this->showFilter($request),
            'listParams' => $this->listParams($request),
            'canEdit' => $canEdit,
            'status' => $this->takeoverStatus(),
            // Übernahme: Länder mit Postleitzahlen (Werte immer aus den aktuellen Zonen).
            'takeoverCountries' => $canEdit ? $this->takeover->availableCountries() : [],
            'writeCountries' => $canEdit ? $this->writer->availableCountries() : [],
            'writeTypes' => PostalZoneWriter::TYPES,
            'partnerOptions' => null !== $form ? $this->partnerOptions() : [],
            'productOptions' => null !== $form ? $this->entityManager->getRepository(Product::class)->findBy([], ['sortOrder' => 'ASC', 'code' => 'ASC']) : [],
        ], new Response(status: $status));
    }

    /**
     * @param list<array{code: string, name: string}> $countries
     *
     * @return PaginatedList<PostalZone>
     */
    private function paginateRows(Request $request, array $countries): PaginatedList
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('z', 'c', 'dp', 'pp')
            ->addSelect('(SELECT MIN(zsp.sortOrder) FROM '.PostalZone::class.' zs JOIN zs.products zsp WHERE zs = z) AS HIDDEN productSort')
            ->from(PostalZone::class, 'z')
            ->join('z.country', 'c')
            ->leftJoin('z.deliveryPartner', 'dp')
            ->leftJoin('z.pickupPartner', 'pp');

        $country = $this->countryFilter($request, $countries);
        if ('' !== $country) {
            $queryBuilder->andWhere('c.code = :country')->setParameter('country', $country);
        }
        $search = $this->search($request);
        if ('' !== $search) {
            if (PostalCodeRangeFilter::apply($queryBuilder, 'z.plz', $search)) {
                // PLZ-Bereich, z. B. 33100-61352
            } elseif (ctype_digit($search)) {
                $queryBuilder->andWhere('z.plz LIKE :plz')->setParameter('plz', $search.'%');
            } else {
                $queryBuilder->andWhere('z.ort LIKE :ort')->setParameter('ort', '%'.addcslashes($search, '%_\\').'%');
            }
        }
        match ($this->showFilter($request)) {
            'no-delivery-partner' => $queryBuilder->andWhere('z.deliveryPartner IS NULL'),
            'no-pickup-partner' => $queryBuilder->andWhere('z.pickupPartner IS NULL'),
            'no-delivery-hours' => $queryBuilder->andWhere('z.deliveryHours IS NULL'),
            'no-pickup-hours' => $queryBuilder->andWhere('z.pickupHours IS NULL'),
            'products' => $queryBuilder->andWhere('z.products IS NOT EMPTY'),
            'edited' => $queryBuilder->andWhere('z.editedAt IS NOT NULL'),
            default => null,
        };

        $rows = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'plz' => ['c.code', 'z.plz'],
                'ort' => ['z.ort', 'z.plz'],
                'deliveryHours' => 'z.deliveryHours',
                'pickupHours' => 'z.pickupHours',
                'products' => 'productSort',
                'deliveryPartner' => 'dp.shortName',
                'pickupPartner' => 'pp.shortName',
                'edited' => 'z.editedAt',
            ],
            defaultSort: 'plz',
            tiebreakers: ['z.ort', 'z.id'],
            defaultPerPage: 50,
        ), $request, 'app_postal_zone_index', $this->filterParams($request));

        if ($rows->count() > 0) {
            // Produkte der Seite in einer Abfrage mitladen.
            $this->entityManager->createQueryBuilder()
                ->select('z', 'zpr')
                ->from(PostalZone::class, 'z')
                ->leftJoin('z.products', 'zpr')
                ->where('z IN (:rows)')
                ->setParameter('rows', $rows->getItems())
                ->getQuery()
                ->getResult();

            // Produktausschlüsse der Partner (Verteilergebiet Zustellung) der Seite mitladen – nur zur Anzeige.
            $partners = [];
            foreach ($rows->getItems() as $row) {
                if (null !== $partner = $row->getDeliveryPartner()) {
                    $partners[spl_object_id($partner)] = $partner;
                }
            }
            if ([] !== $partners) {
                $this->entityManager->createQueryBuilder()
                    ->select('p', 'pep')
                    ->from(Partner::class, 'p')
                    ->leftJoin('p.excludedProducts', 'pep')
                    ->where('p IN (:partners)')
                    ->setParameter('partners', array_values($partners))
                    ->getQuery()
                    ->getResult();
            }
        }

        return $rows;
    }

    /**
     * Stand je Land: Anzahl, aus welcher Zonen-Version und wann übernommen, wie viele von Hand geändert.
     *
     * @return list<array{country: string, rows: int, version: ?string, takenAt: ?\DateTimeImmutable, edited: int}>
     */
    private function takeoverStatus(): array
    {
        $rows = $this->entityManager->getConnection()->fetchAllAssociative(
            'SELECT pzo_cntcode AS country, COUNT(*) AS cnt, MAX(pzo_taken_at) AS taken_at, MAX(pzo_source_valid_to) AS valid_to,
                    SUM(CASE WHEN pzo_source_valid_to IS NULL THEN 1 ELSE 0 END) AS current_rows,
                    SUM(CASE WHEN pzo_edited_at IS NOT NULL THEN 1 ELSE 0 END) AS edited
             FROM spzo_postal_zone GROUP BY pzo_cntcode ORDER BY pzo_cntcode'
        );

        return array_map(static fn (array $row): array => [
            'country' => (string) $row['country'],
            'rows' => (int) $row['cnt'],
            'version' => (int) $row['current_rows'] > 0 ? null : (new \DateTimeImmutable((string) $row['valid_to']))->format('d.m.Y'),
            'takenAt' => null === $row['taken_at'] ? null : new \DateTimeImmutable((string) $row['taken_at']),
            'edited' => (int) $row['edited'],
        ], $rows);
    }

    /**
     * @return list<array{code: string, name: string}>
     */
    private function countriesWithData(): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('DISTINCT c.code', 'c.name')
            ->from(PostalZone::class, 'z')
            ->join('z.country', 'c')
            ->orderBy('c.name')
            ->getQuery()
            ->getArrayResult();
    }

    /**
     * @return list<array{shortName: string, name: string}>
     */
    private function partnerOptions(): array
    {
        return $this->entityManager->createQueryBuilder()
            ->select('p.shortName', 'p.name')
            ->from(Partner::class, 'p')
            ->where('p.shortName IS NOT NULL')
            ->andWhere('p.active = true')
            ->orderBy('p.shortName')
            ->getQuery()
            ->getArrayResult();
    }

    private function search(Request $request): string
    {
        return mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
    }

    /**
     * @param list<array{code: string, name: string}> $countries
     */
    private function countryFilter(Request $request, array $countries): string
    {
        $code = strtoupper(trim((string) $request->query->get('country', '')));

        return in_array($code, array_column($countries, 'code'), true) ? $code : '';
    }

    private function showFilter(Request $request): string
    {
        $show = (string) $request->query->get('show', '');

        return array_key_exists($show, self::SHOW_FILTERS) ? $show : '';
    }

    /**
     * @return array<string, string>
     */
    private function filterParams(Request $request): array
    {
        $country = strtoupper(trim((string) $request->query->get('country', '')));

        return array_filter([
            'q' => $this->search($request),
            'country' => 1 === preg_match('/^[A-Z]{2}$/', $country) ? $country : '',
            'show' => $this->showFilter($request),
        ], static fn (string $value): bool => '' !== $value);
    }

    /**
     * @return array<string, string>
     */
    private function listParams(Request $request): array
    {
        return array_merge($this->filterParams($request), $this->listQuery($request));
    }
}

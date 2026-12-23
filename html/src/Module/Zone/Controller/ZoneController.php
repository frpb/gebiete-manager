<?php

namespace App\Module\Zone\Controller;

use App\Module\Country\Entity\Country;
use App\Module\Country\Repository\CountryRepository;
use App\Module\Zone\Entity\Zone;
use App\Module\Zone\Entity\ZoneType;
use App\Module\Zone\Form\ZoneFormType;
use App\Module\Partner\Entity\Partner;
use App\Module\PostalZone\Service\DistanceRefresher;
use App\Module\PostalZone\Service\PostalZoneTakeover;
use App\Module\Product\Entity\Product;
use App\Module\Zone\Service\ZoneCompressor;
use App\Module\Zone\Service\ZoneOverlapFinder;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\ORM\EntityManagerInterface;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\Listing\PaginatedList;
use App\Module\Listing\ZipSearch;
use Symfony\Component\Form\FormInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Zonenliste: Ansehen für alle angemeldeten Benutzer (Lese-Modus, Schloss zu).
 * Bearbeiten erst nach Entsperren (?mode=edit) und nur mit ROLE_ZONE_EDIT.
 */
#[Route('/zones')]
final class ZoneController extends AbstractListController
{
    public const EDIT_ROLE = 'ROLE_ZONE_EDIT';

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly CountryRepository $countryRepository,
        private readonly ZoneOverlapFinder $overlapFinder,
        private readonly ZoneVersionService $versionService,
        private readonly ZoneCompressor $compressor,
        private readonly DistanceRefresher $distanceRefresher,
    ) {
    }

    /** Verteilergebiet Zustellung geändert: Entfernungen des aktuellen Stands löschen bzw. neu ermitteln. */
    private function refreshDistances(ZoneType $type): void
    {
        if (PostalZoneTakeover::TYPE_DELIVERY_PARTNER === $type->getId() && null !== $hint = $this->distanceRefresher->afterChange()) {
            $this->addFlash('info', $hint);
        }
    }

    #[Route('', name: 'app_zone_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        return $this->renderList($request, $this->resolveType($request), $this->resolveCountry($request));
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/new', name: 'app_zone_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $country = $this->resolveCountry($request);
        $copySourceId = $request->query->getInt('copy');
        $copySource = $copySourceId > 0 ? $this->entityManager->find(Zone::class, $copySourceId) : null;
        if (null === $copySource && $copySourceId > 0 && $request->isMethod('GET')) {
            throw $this->createNotFoundException('Der Eintrag zum Kopieren wurde nicht gefunden.');
        }

        $type = $copySource?->getType() ?? $this->resolveType($request);

        // Das Land kommt immer aus dem Filter; für deaktivierte Länder werden keine Einträge angelegt.
        if (null === $country || !$country->isActive()) {
            $this->addFlash('danger', null === $country
                ? 'Es gibt keine aktiven Länder. Bitte zuerst ein Land anlegen oder aktivieren.'
                : sprintf('Das Land %s ist deaktiviert. Neue Einträge sind nur für aktive Länder möglich.', $country->getLabel()));

            return $this->redirectToZoneList($request, $type, $country);
        }

        $zone = new Zone($type);
        $zone->setCountry($country);
        // Neu und Kopie erhalten immer den Standardzeitraum 01.01.2001 – 31.12.2099 (in der Oberfläche nicht sichtbar).
        $zone->applyDefaultPeriod();
        if (null !== $copySource) {
            $zone->setZipFrom($copySource->getZipFrom());
            $zone->setZipTo($copySource->getZipTo());
            $zone->setValue($copySource->getValue());
            $zone->setPartner($copySource->getPartner());
            $zone->setProducts($copySource->getProducts());
        }

        $form = $this->createZoneForm($zone, $request);
        $form->handleRequest($request);

        // Überschneidungen sind erlaubt; die Liste weist darauf hin (ZoneOverlapFinder).
        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($zone);
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Der Eintrag für %s wurde angelegt.', $zone->getCountryCode()));
            $this->refreshDistances($zone->getType());

            return $this->redirectToZoneList($request, $zone->getType(), $country, $zone);
        }

        return $this->renderList($request, $zone->getType(), $country, $form, null, $copySource?->getId(), $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/edit', name: 'app_zone_edit', requirements: ['id' => '\d+'], methods: ['GET', 'POST'])]
    public function edit(Request $request, int $id): Response
    {
        $country = $this->resolveCountry($request);
        $zone = $this->findZoneOrFail($id);
        if (!$zone->isEditable()) {
            return $this->rejectClosedVersion($request, $zone, $country);
        }
        $form = $this->createZoneForm($zone, $request);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Der Eintrag für %s wurde gespeichert.', $zone->getCountryCode()));
            $this->refreshDistances($zone->getType());

            return $this->redirectToZoneList($request, $zone->getType(), $country, $zone);
        }

        return $this->renderList($request, $zone->getType(), $country, $form, $zone->getId(), null, $form->isSubmitted() ? 422 : 200);
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/{id}/delete', name: 'app_zone_delete', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function delete(Request $request, int $id): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $zone = $this->findZoneOrFail($id);
        if (!$zone->isEditable()) {
            return $this->rejectClosedVersion($request, $zone, $this->resolveCountry($request));
        }
        $type = $zone->getType();
        $label = $zone->getLabel();

        $this->entityManager->remove($zone);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Der Eintrag %s wurde gelöscht.', $label));
        $this->refreshDistances($type);

        return $this->redirectToZoneList($request, $type, $this->resolveCountry($request));
    }

    /**
     * "Bereiche komprimieren": aneinandergrenzende Bereiche mit gleichem Wert im aktuellen Bestand des gewählten
     * Zonentyps und Landes zusammenfassen (ZoneCompressor).
     */
    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/compress', name: 'app_zone_compress', methods: ['POST'])]
    public function compress(Request $request): RedirectResponse
    {
        $type = $this->resolveType($request);
        $country = $this->resolveCountry($request);
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            $this->addFlash('danger', 'Das Formular ist abgelaufen. Bitte erneut versuchen.');

            return $this->redirectToZoneList($request, $type, $country);
        }
        if (null === $country) {
            return $this->redirectToZoneList($request, $type, $country);
        }

        $result = $this->compressor->compress($type->getId(), $country->getCode());
        $this->addFlash('success', 0 === $result['chains']
            ? sprintf('Nichts zu komprimieren: In %s gibt es keine aneinandergrenzenden Bereiche mit gleichem Wert.', $country->getCode())
            : sprintf('%s komprimiert: %d Einträge → %d (%d %s zusammengefasst).', $country->getCode(), $result['before'], $result['after'],
                $result['chains'], 1 === $result['chains'] ? 'Bereich' : 'Bereiche'));

        $params = $this->listParams($request, $type, $country);
        unset($params['page']);

        return $this->redirectToRoute('app_zone_index', $params);
    }

    /**
     * Abgeschlossene Versionen (gültig bis gesetzt) sind in der Zonenliste schreibgeschützt.
     */
    private function rejectClosedVersion(Request $request, Zone $zone, ?Country $country): RedirectResponse
    {
        $this->addFlash('danger', sprintf(
            'Der Eintrag %s ist eine abgeschlossene Version (gültig ab %s) und kann nicht bearbeitet oder gelöscht werden.',
            $zone->getLabel(),
            $zone->getValidTo()?->format('d.m.Y') ?? '–',
        ));

        return $this->redirectToZoneList($request, $zone->getType(), $country);
    }

    /**
     * Das Formular postet immer explizit an die aktuelle URL (inkl. ?copy=, ?type=, ?country=).
     * Ohne action würde der Browser innerhalb des Turbo-Frames an die Seiten-URL (/zones) posten,
     * die nur GET erlaubt.
     */
    private function createZoneForm(Zone $zone, Request $request): FormInterface
    {
        return $this->createForm(ZoneFormType::class, $zone, [
            'action' => $request->getRequestUri(),
        ]);
    }

    private function renderList(
        Request $request,
        ZoneType $type,
        ?Country $country,
        ?FormInterface $form = null,
        ?int $editId = null,
        ?int $copySourceId = null,
        int $status = 200,
    ): Response {
        $zones = $this->paginateZones($request, $type, $country);
        $editMode = $this->isEditMode($request);
        $listParams = $this->listParams($request, $type, $country);

        // Ziel des Schlosses: dieselbe Liste im jeweils anderen Modus (Seite und Sortierung bleiben).
        $lockToggleParams = $listParams;
        if ($editMode) {
            unset($lockToggleParams['mode']);
        } else {
            $lockToggleParams['mode'] = 'edit';
        }

        // Wo die Formularzeile erscheint: anstelle der bearbeiteten Zeile, unter der kopierten Zeile
        // oder – falls diese nicht auf der aktuellen Seite ist – oben.
        $formPosition = null;
        $formAnchorId = null;
        if (null !== $form) {
            $listedIds = array_map(static fn (Zone $zone): ?int => $zone->getId(), $zones->getItems());
            if (null !== $editId && in_array($editId, $listedIds, true)) {
                $formPosition = 'edit';
                $formAnchorId = $editId;
            } elseif (null !== $copySourceId && in_array($copySourceId, $listedIds, true)) {
                $formPosition = 'copy';
                $formAnchorId = $copySourceId;
            } else {
                $formPosition = 'top';
            }
        }

        return $this->render('zone/index.html.twig', [
            'zones' => $zones,
            'form' => $form,
            'formPosition' => $formPosition,
            'formAnchorId' => $formAnchorId,
            'types' => $this->findAllTypes(),
            'currentType' => $type,
            'valueLabel' => $type->getValueLabel(),
            'valuePlaceholder' => $type->getValuePlaceholder() ?? '',
            'isPartnerType' => $type->isPartnerType(),
            // Autovervollständigung des Systempartner-Felds: aktive Partner mit Kürzel.
            'partnerOptions' => null !== $form && $type->isPartnerType() ? $this->findPartnerOptions() : [],
            'isProductType' => $type->isProductType(),
            // Autovervollständigung des Produkt-Felds (mehrere Produkte mit | getrennt).
            'productOptions' => null !== $form && $type->isProductType() ? $this->findProductOptions() : [],
            'countries' => $this->countryRepository->findSelectable($country),
            'currentCountry' => $country,
            'listParams' => $listParams,
            'editMode' => $editMode,
            'canEdit' => $this->isGranted(self::EDIT_ROLE),
            'lockToggleParams' => $lockToggleParams,
            // Versionen: aktueller Bestand (null) oder gesicherte Version (gültig bis), siehe ZoneVersionService.
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => $this->resolveVersion($request),
            // Überschneidungen: je Zeile der aktuellen Seite und Gesamtzahl im Land und in der Version.
            'overlaps' => $this->overlapFinder->findForZones($zones->getItems()),
            'overlapCount' => null === $country ? 0 : $this->overlapFinder->countOverlapping($type, $country, $this->resolveVersion($request)),
            // "Bereiche komprimieren": nur im Bearbeiten-Modus und im aktuellen Bestand; Vorschau für den Knopf.
            'compressPreview' => $editMode && null !== $country && null === $this->resolveVersion($request)
                ? $this->compressor->preview($type->getId(), $country->getCode())
                : null,
        ], new Response(status: $status));
    }

    /**
     * @return PaginatedList<Zone>
     */
    private function paginateZones(Request $request, ZoneType $type, ?Country $country): PaginatedList
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('z', 'zp')
            ->from(Zone::class, 'z')
            // Partner gleich mitladen (Kürzel in der Liste, Sortierung nach Kürzel).
            ->leftJoin('z.partner', 'zp')
            ->where('z.type = :type')
            ->setParameter('type', $type);

        if ($type->isProductType()) {
            // Sortierung nach Produkt: erstes Produkt der Zeile in gepflegter Reihenfolge.
            $queryBuilder->addSelect('(SELECT MIN(zsp.sortOrder) FROM '.Zone::class.' zs JOIN zs.products zsp WHERE zs = z) AS HIDDEN productSort');
        }

        if (null === $country) {
            // Ohne aktive Länder gibt es nichts anzuzeigen.
            $queryBuilder->andWhere('1 = 0');
        } else {
            $queryBuilder->andWhere('z.country = :country')->setParameter('country', $country);
        }

        // Nur eine Version zeigen: standardmäßig den aktuellen Bestand (gültig bis leer).
        $version = $this->resolveVersion($request);
        if (null === $version) {
            $queryBuilder->andWhere('z.validTo IS NULL');
        } else {
            $queryBuilder->andWhere('z.validTo = :version')->setParameter('version', $version, 'date_immutable');
        }

        // PLZ-Suche: alle Bereiche, die die gesuchte PLZ bzw. den Bereich von–bis berühren.
        ZipSearch::apply($queryBuilder, $request);

        $zones = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'zipFrom' => 'z.zipFrom',
                'zipTo' => 'z.zipTo',
                // Stunden numerisch, Partner nach Kürzel aus der Partnerliste, sonst als Text.
                'value' => match (true) {
                    $type->isHourType() => ['LENGTH(z.value)', 'z.value'],
                    $type->isPartnerType() => 'zp.shortName',
                    $type->isProductType() => 'productSort',
                    default => 'z.value',
                },
            ],
            defaultSort: 'zipFrom',
            tiebreakers: ['z.zipTo', 'z.id'],
            defaultPerPage: 50,
        ), $request, 'app_zone_index', $this->filterParams($request, $type, $country));

        if ($type->isProductType() && $zones->count() > 0) {
            // Produkte der Seite in einer Abfrage mitladen (statt einer Abfrage je Zeile).
            $this->entityManager->createQueryBuilder()
                ->select('z', 'zpr')
                ->from(Zone::class, 'z')
                ->leftJoin('z.products', 'zpr')
                ->where('z IN (:zones)')
                ->setParameter('zones', $zones->getItems())
                ->getQuery()
                ->getResult();
        }

        return $zones;
    }

    /**
     * Vorschläge für das Produkt-Feld (Produktausschluss): nur aktive Produkte der Produktliste.
     *
     * @return list<Product>
     */
    private function findProductOptions(): array
    {
        return $this->entityManager->getRepository(Product::class)->findBy(['active' => true], ['sortOrder' => 'ASC', 'code' => 'ASC']);
    }

    /**
     * Nach dem Speichern bleiben Filter, Sortierung und Seite erhalten. Wurde ein Eintrag für ein
     * anderes Land gespeichert, wechselt der Filter auf dieses Land, damit die Zeile sichtbar ist.
     */
    private function redirectToZoneList(Request $request, ZoneType $type, ?Country $country, ?Zone $savedZone = null): RedirectResponse
    {
        $params = $this->listParams($request, $type, $country);
        if (null !== $savedZone && $savedZone->getCountry() !== $country) {
            $params = $this->listParams($request, $type, $savedZone->getCountry());
            unset($params['page']);
        }

        return $this->redirectToRoute('app_zone_index', $params);
    }

    /**
     * Filter + Listenzustand (Sortierung, Seite, Seitengröße) für Links und Redirects.
     *
     * @return array<string, string>
     */
    private function listParams(Request $request, ZoneType $type, ?Country $country): array
    {
        return array_merge($this->filterParams($request, $type, $country), $this->listQuery($request));
    }

    /**
     * Filter inkl. Modus: ?mode=edit bleibt beim Sortieren, Blättern, Filtern und nach dem Speichern erhalten.
     *
     * @return array<string, string>
     */
    private function filterParams(Request $request, ZoneType $type, ?Country $country): array
    {
        return array_filter([
            'type' => $type->getCode(),
            'country' => $country?->getCode(),
            'version' => $this->resolveVersion($request)?->format('Y-m-d'),
            ZipSearch::PARAM => ZipSearch::param($request),
            'mode' => $this->isEditMode($request) ? 'edit' : null,
        ], static fn (?string $value): bool => null !== $value);
    }

    /**
     * @return list<array{shortName: string, name: string}>
     */
    private function findPartnerOptions(): array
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

    /**
     * Version aus ?version=JJJJ-MM-TT – nur wenn es eine gesicherte Version mit diesem "gültig bis" gibt.
     * Sonst (auch ohne Angabe) null = aktueller Bestand.
     */
    private function resolveVersion(Request $request): ?\DateTimeImmutable
    {
        $input = trim((string) $request->query->get('version', ''));
        if ('' === $input) {
            return null;
        }
        $version = \DateTimeImmutable::createFromFormat('!Y-m-d', $input);
        if (false === $version || $version->format('Y-m-d') !== $input || !$this->versionService->versionExists($version)) {
            return null;
        }

        return $version;
    }

    /**
     * Bearbeiten-Modus (Schloss offen): nur mit ROLE_ZONE_EDIT. In der Liste per ?mode=edit,
     * Bearbeiten/Anlegen/Löschen sind ohnehin nur entsperrt erreichbar. Ohne Berechtigung wird
     * ?mode=edit ignoriert – die Liste bleibt im Lese-Modus.
     * Gesicherte Versionen (?version=…) sind immer nur zum Ansehen; bearbeitbar ist nur der aktuelle Bestand.
     */
    private function isEditMode(Request $request): bool
    {
        if (!$this->isGranted(self::EDIT_ROLE) || null !== $this->resolveVersion($request)) {
            return false;
        }

        return 'app_zone_index' !== $request->attributes->get('_route') || 'edit' === $request->query->get('mode');
    }

    /**
     * @return list<ZoneType>
     */
    private function findAllTypes(): array
    {
        return $this->entityManager->getRepository(ZoneType::class)->findBy([], ['sort' => 'ASC', 'label' => 'ASC']);
    }

    /**
     * Zonentyp aus ?type=<Code>; ohne Angabe der erste Typ in der Sortierung.
     */
    private function resolveType(Request $request): ZoneType
    {
        $code = strtoupper(trim((string) $request->query->get('type', '')));
        $type = '' === $code
            ? ($this->findAllTypes()[0] ?? null)
            : $this->entityManager->getRepository(ZoneType::class)->findOneBy(['code' => $code]);

        if (null === $type) {
            throw $this->createNotFoundException('Der Zonentyp wurde nicht gefunden.');
        }

        return $type;
    }

    /**
     * Die Liste ist immer nach einem Land gefiltert. Ein ausdrücklich gewähltes Land gilt auch,
     * wenn es deaktiviert ist (bestehende Einträge bleiben einsehbar). Ohne bzw. mit unbekanntem
     * ?country= wird das Standardland gewählt (DE, sonst erstes aktives Land).
     * Null nur, wenn es keine aktiven Länder gibt.
     */
    private function resolveCountry(Request $request): ?Country
    {
        $code = strtoupper(trim((string) $request->query->get('country', '')));

        return ('' !== $code ? $this->countryRepository->find($code) : null)
            ?? $this->countryRepository->findDefault();
    }

    private function findZoneOrFail(int $id): Zone
    {
        $zone = $this->entityManager->find(Zone::class, $id);
        if (null === $zone) {
            throw $this->createNotFoundException('Der Eintrag wurde nicht gefunden.');
        }

        return $zone;
    }
}

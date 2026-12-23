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
use App\Module\Authentication\Entity\User;
use App\Module\PostalZone\Service\DistanceJob;
use App\Module\PostalZone\Service\DistanceRefresher;
use App\Module\PostalZone\Service\PostalZoneDistance;
use App\Module\Zone\Service\VersionChangeTracker;
use Doctrine\ORM\QueryBuilder;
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
        'no-distance' => 'Ohne Entfernung',
        'since-version' => 'Seit letzter Version geändert',
    ];

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly PostalZoneTakeover $takeover,
        private readonly PostalZoneWriter $writer,
        private readonly VersionChangeTracker $changeTracker,
        private readonly PostalZoneDistance $distance,
        private readonly DistanceJob $distanceJob,
        private readonly DistanceRefresher $distanceRefresher,
    ) {
    }

    /**
     * Entfernungen im Hintergrund abfragen (Messenger, Container osl-worker): fehlende oder mit refresh=1 alle neu.
     * Der Starter wird beim nächsten Seitenaufruf nach dem Ende informiert (DistanceJobNotifier).
     */
    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/distance', name: 'app_postal_zone_distance', methods: ['POST'])]
    public function distance(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-distance', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }
        $user = $this->getUser();
        try {
            $job = $this->distanceJob->start(
                $request->request->getBoolean('refresh'),
                $user instanceof User ? (int) $user->getId() : 0,
                (string) $user?->getUserIdentifier(),
            );
            $this->addFlash('success', sprintf(
                'Die Abfrage von %s Entfernungen läuft im Hintergrund. Du kannst weiterarbeiten – sobald alle aktuell sind, erscheint hier eine Meldung.',
                number_format($job['total'], 0, ',', '.'),
            ));
        } catch (\DomainException $exception) {
            $this->addFlash('danger', $exception->getMessage());
        }

        return $this->redirectToRoute('app_postal_zone_index', $this->listParams($request));
    }

    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/distance/cancel', name: 'app_postal_zone_distance_cancel', methods: ['POST'])]
    public function cancelDistance(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-distance', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }
        $this->distanceJob->cancel();
        $this->addFlash('warning', 'Die Abfrage der Entfernungen wird abgebrochen. Bereits abgefragte Entfernungen bleiben gespeichert.');

        return $this->redirectToRoute('app_postal_zone_index', $this->listParams($request));
    }

    /** Stand der Hintergrundabfrage (Turbo-Frame, lädt sich während der Abfrage alle 5 Sekunden neu). */
    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/distance/status', name: 'app_postal_zone_distance_status', methods: ['GET'])]
    public function distanceStatus(Request $request): Response
    {
        return $this->render('postal_zone/_distance_job.html.twig', $this->distanceJobView() + ['listParams' => $this->listParams($request)]);
    }

    /** @return array{distanceStatus: array<string, mixed>, distanceConfigured: bool, distanceJob: ?array<string, mixed>} */
    private function distanceJobView(): array
    {
        return [
            'distanceStatus' => $this->distance->status(),
            'distanceConfigured' => $this->distance->isConfigured(),
            'distanceJob' => $this->distanceJob->get(),
        ];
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
            // Anderer zustellender Partner → Entfernung aus dem Zwischenspeicher (oder leer bis zur nächsten Abfrage).
            $this->distance->applyCached($zone->getCountry()->getCode());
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
            // Bereits bekannte Entfernungen (Zwischenspeicher) gleich übernehmen.
            $this->distance->applyCached();
            $this->addFlash('success', sprintf(
                '%s Zeilen für %s aus den aktuellen Zonen übernommen (vorher geleert: %s Zeilen). Mit Verteilergebiet Zustellung: %s, mit Laufzeit Zustellung: %s, mit Produktausschluss: %s.%s',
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

    /**
     * "Daten verwerfen": leert die PLZ-Zuordnung komplett (alle Länder, auch von Hand geänderte Zeilen), damit sie bei
     * Bedarf mit "Daten holen" neu aufgebaut werden kann. Die Zonen selbst bleiben unverändert.
     */
    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/clear', name: 'app_postal_zone_clear', methods: ['POST'])]
    public function clear(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-clear', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $deleted = $this->writer->clearAll();
        $this->addFlash('success', 0 === $deleted
            ? 'Die PLZ-Zuordnung war bereits leer.'
            : sprintf('PLZ-Zuordnung verworfen: %s Zeilen entfernt. Die Zonen sind unverändert – mit „Daten holen“ neu aufbauen.', number_format($deleted, 0, ',', '.')));

        return $this->redirectToRoute('app_postal_zone_index');
    }

    /** Alle von Hand geänderten Zeilen eines Landes wieder auf die Werte der aktuellen Zonen setzen. */
    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/discard', name: 'app_postal_zone_discard', methods: ['POST'])]
    public function discard(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-discard', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $country = strtoupper(trim((string) $request->request->get('country', '')));
        $result = $this->takeover->discardEdits('' === $country ? null : $country);
        if (0 === $result['rows']) {
            $this->addFlash('info', 'Es gibt keine von Hand geänderten Zeilen'.('' === $country ? '' : ' für '.$country).'.');
        } else {
            // Partner können wieder andere sein: Entfernungen aus dem Zwischenspeicher übernehmen.
            $this->distance->applyCached();
            $this->addFlash('success', sprintf(
                'Änderungen verworfen: %s Zeilen für %s haben wieder die Werte der aktuellen Zonen.',
                number_format($result['rows'], 0, ',', '.'),
                implode(', ', $result['countries']),
            ));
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
            // Alle Typen geschrieben: Die Werte stehen vollständig in den Zonen, die Liste wird bis zum nächsten
            // "Daten holen" geleert. Bei einzelnen Typen bleibt sie, sonst gingen nicht geschriebene Änderungen verloren.
            $cleared = count($result) === count(PostalZoneWriter::TYPES) ? $this->writer->clear($country) : null;
            $this->addFlash('success', sprintf('Aktuelle Zonen für %s geschrieben. %s.%s', $country, implode('; ', $lines), null !== $cleared
                ? sprintf(' Die PLZ-Zuordnung %s wurde geleert (%s Zeilen) – „Daten holen“ baut sie bei Bedarf neu auf.', $country, number_format($cleared, 0, ',', '.'))
                : ' Es wurden nicht alle Zonentypen geschrieben, deshalb bleibt die PLZ-Zuordnung stehen.'));
            // Verteilergebiet Zustellung geschrieben: Entfernungen des aktuellen Stands löschen bzw. neu ermitteln.
            if (isset($result[PostalZoneTakeover::TYPE_DELIVERY_PARTNER]) && null !== $hint = $this->distanceRefresher->afterChange()) {
                $this->addFlash('info', $hint);
            }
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

    /**
     * Sammeländerung: mehrere Zeilen auf einmal (angehakte Zeilen oder alle Treffer der aktuellen Suche/Filter).
     * Leere Felder bleiben unverändert, "leeren" löscht den Wert; Produktausschluss hinzufügen, entfernen oder ersetzen.
     * Alles in einer Transaktion; die Zeilen gelten danach als von Hand geändert.
     */
    #[IsGranted(self::EDIT_ROLE)]
    #[Route('/bulk', name: 'app_postal_zone_bulk', methods: ['POST'])]
    public function bulk(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('postal-zone-bulk', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }
        $back = $this->redirectToRoute('app_postal_zone_index', $this->listParams($request));
        $connection = $this->entityManager->getConnection();
        $input = $request->request->all('bulk');
        $text = static fn (string $key): string => trim((string) ($input[$key] ?? ''));

        // Zu ändernde Werte prüfen.
        $set = [];
        $summary = [];
        $errors = [];
        foreach (['deliveryHours' => ['pzo_delivery_hours', 'Laufzeit Zustellung'], 'pickupHours' => ['pzo_pickup_hours', 'Laufzeit Abholung']] as $key => [$column, $label]) {
            if (!empty($input[$key.'Clear'])) {
                [$set[$column], $summary[]] = [null, $label.' geleert'];
            } elseif ('' !== $text($key)) {
                if (1 !== preg_match('/^\d{1,4}$/', $text($key))) {
                    $errors[] = $label.': bitte eine ganze Zahl in Stunden eingeben, z. B. 24.';
                } else {
                    [$set[$column], $summary[]] = [(int) $text($key), $label.' = '.(int) $text($key).' Std.'];
                }
            }
        }
        foreach (['deliveryPartner' => ['pzo_delivery_relid', 'Verteilergebiet Zustellung'], 'pickupPartner' => ['pzo_pickup_relid', 'Verteilergebiet Abholung']] as $key => [$column, $label]) {
            if (!empty($input[$key.'Clear'])) {
                [$set[$column], $summary[]] = [null, $label.' geleert'];
            } elseif ('' !== $text($key)) {
                $code = strtoupper($text($key));
                $partnerId = $connection->fetchOne('SELECT rel_id FROM srel_partner WHERE rel_bez = ?', [$code]);
                if (false === $partnerId) {
                    $errors[] = sprintf('%s: einen Systempartner mit dem Kürzel „%s“ gibt es nicht.', $label, $code);
                } else {
                    [$set[$column], $summary[]] = [(int) $partnerId, $label.' = '.$code];
                }
            }
        }
        $productMode = in_array($input['productsMode'] ?? '', ['add', 'remove', 'replace'], true) ? $input['productsMode'] : 'add';
        $codes = array_values(array_unique(array_filter(array_map(static fn (string $code): string => strtoupper(trim($code)), preg_split('/[|,;\s]+/', $text('products'))))));
        if ([] !== $codes) {
            $missing = array_diff($codes, array_map('strval', $connection->fetchFirstColumn('SELECT prd_code FROM sprd_product')));
            if ([] !== $missing) {
                $errors[] = sprintf('Produktausschluss: „%s“ gibt es nicht.', implode('“, „', $missing));
            }
        }
        // "leeren": alle Produktausschlüsse der Zeilen entfernen (wie Ersetzen durch keinen), unabhängig von der gewählten Art.
        $replaceProducts = !empty($input['productsClear']);
        if ($replaceProducts) {
            $productMode = 'replace';
            $codes = [];
        }
        if ([] !== $codes || $replaceProducts) {
            $summary[] = match ($productMode) {
                'add' => 'Produktausschluss + '.implode('|', $codes),
                'remove' => 'Produktausschluss − '.implode('|', $codes),
                'replace' => [] === $codes ? 'Produktausschluss geleert' : 'Produktausschluss = '.implode('|', $codes),
            };
        }
        if ([] !== $errors) {
            $this->addFlash('danger', 'Sammeländerung nicht gespeichert. '.implode(' ', $errors));

            return $back;
        }
        if ([] === $set && [] === $codes && !$replaceProducts) {
            $this->addFlash('warning', 'Sammeländerung: Es wurde kein Wert eingetragen – nichts geändert.');

            return $back;
        }

        // Betroffene Zeilen: alle Treffer der Suche oder die angehakten.
        if ('1' === (string) $request->request->get('all')) {
            $ids = array_map('intval', array_column(
                $this->filteredQuery($request, $this->countriesWithData())->select('z.id')->getQuery()->getScalarResult(),
                'id',
            ));
        } else {
            $ids = array_values(array_unique(array_filter(array_map('intval', $request->request->all('ids')))));
        }
        if ([] === $ids) {
            $this->addFlash('warning', 'Sammeländerung: Es ist keine Zeile ausgewählt.');

            return $back;
        }

        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $connection->transactional(function () use ($connection, $ids, $set, $codes, $productMode, $replaceProducts, $now): void {
            foreach (array_chunk($ids, 1000) as $chunk) {
                $in = implode(',', $chunk);
                $assignments = ['pzo_edited_at = ?'];
                $params = [$now];
                foreach ($set as $column => $value) {
                    $assignments[] = $column.' = ?';
                    $params[] = $value;
                }
                $connection->executeStatement('UPDATE spzo_postal_zone SET '.implode(', ', $assignments).' WHERE pzo_id IN ('.$in.')', $params);

                // Ersetzen nur mit angegebenen Produkten oder ausdrücklich "leeren" – sonst bleibt der Produktausschluss.
                if ('replace' === $productMode && ([] !== $codes || $replaceProducts)) {
                    $connection->executeStatement('DELETE FROM spzo_postal_zone_product WHERE pzp_pzoid IN ('.$in.')');
                } elseif ('remove' === $productMode && [] !== $codes) {
                    $connection->executeStatement(
                        'DELETE FROM spzo_postal_zone_product WHERE pzp_pzoid IN ('.$in.') AND pzp_prdcode IN ('.implode(',', array_fill(0, count($codes), '?')).')',
                        $codes,
                    );
                }
                if (in_array($productMode, ['add', 'replace'], true) && [] !== $codes) {
                    $values = [];
                    $params = [];
                    foreach ($chunk as $id) {
                        foreach ($codes as $code) {
                            $values[] = '(?, ?)';
                            array_push($params, $id, $code);
                        }
                    }
                    $connection->executeStatement('INSERT IGNORE INTO spzo_postal_zone_product (pzp_pzoid, pzp_prdcode) VALUES '.implode(', ', $values), $params);
                }
            }
        });
        if (array_key_exists('pzo_delivery_relid', $set)) {
            $this->distance->applyCached();
        }
        // Geänderte Zeilen sind im EntityManager evtl. schon geladen: nicht mit alten Werten weiterarbeiten.
        $this->entityManager->clear();

        $this->addFlash('success', sprintf('%s %s geändert: %s.', number_format(count($ids), 0, ',', '.'), 1 === count($ids) ? 'Zeile' : 'Zeilen', implode(', ', $summary)));

        return $back;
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
            // Entfernungen (Distance-API): Stand des Zwischenspeichers und ob ein Token hinterlegt ist.
            'distanceView' => $canEdit ? $this->distanceJobView() : null,
            // Auswahllisten für die Einzelbearbeitung und die Sammeländerung.
            'partnerOptions' => $canEdit ? $this->partnerOptions() : [],
            // Vorschläge für den Produktausschluss: nur aktive Produkte.
            'productOptions' => $canEdit ? $this->entityManager->getRepository(Product::class)->findBy(['active' => true], ['sortOrder' => 'ASC', 'code' => 'ASC']) : [],
        ], new Response(status: $status));
    }

    /**
     * @param list<array{code: string, name: string}> $countries
     *
     * @return PaginatedList<PostalZone>
     */
    private function paginateRows(Request $request, array $countries): PaginatedList
    {
        $queryBuilder = $this->filteredQuery($request, $countries);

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
                'distance' => 'z.distanceKm',
            ],
            defaultSort: 'plz',
            tiebreakers: ['z.ort', 'z.id'],
            defaultPerPage: 50,
        ), $request, 'app_postal_zone_index', $this->filterParams($request));

        return $this->preloadRows($rows);
    }

    /**
     * Abfrage der Liste mit Suche und Filtern (Land, Anzeigen) – auch Grundlage für "alle Treffer" der Sammeländerung.
     *
     * @param list<array{code: string, name: string}> $countries
     */
    private function filteredQuery(Request $request, array $countries): QueryBuilder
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
            'no-distance' => $queryBuilder->andWhere('z.distanceKm IS NULL'),
            // Werte weichen von dem ab, was die Zonen der letzten Version für die PLZ ergeben (VersionChangeTracker).
            'since-version' => [] !== ($changedIds = array_keys($this->changeTracker->changes('postalZones')['rows'] ?? []))
                ? $queryBuilder->andWhere('z.id IN (:changedIds)')->setParameter('changedIds', $changedIds)
                : $queryBuilder->andWhere('1 = 0'),
            default => null,
        };

        return $queryBuilder;
    }

    /**
     * @param PaginatedList<PostalZone> $rows
     *
     * @return PaginatedList<PostalZone>
     */
    private function preloadRows(PaginatedList $rows): PaginatedList
    {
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

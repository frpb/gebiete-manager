<?php

namespace App\Module\PostalCode\Controller;

use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\PostalCode\Entity\PostalCode;
use App\Module\PostalCode\Search\PostalCodeRangeFilter;
use App\Module\PostalCode\Service\PostalCodeCheck;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Suche in den Postleitzahlen je Land (nur lesen; befüllt über app:postal-code:import).
 *
 * Suchbegriff: von-bis = PLZ-Bereich (33100-33104), nur Ziffern = PLZ beginnt mit …, sonst Ort, Ortsteil oder Gemeinde enthält …
 */
#[IsGranted('ROLE_USER')]
#[Route('/postal-codes')]
final class PostalCodeController extends AbstractListController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'app_postal_code_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $search = mb_substr(trim((string) $request->query->get('q', '')), 0, 60);
        $states = $this->distinctValues('p.bundesland');
        $types = $this->distinctValues('p.plzArt');
        $state = in_array($request->query->get('state'), $states, true) ? (string) $request->query->get('state') : '';
        // Länder, für die PLZ vorliegen (Code => Name).
        $countries = $this->entityManager->createQueryBuilder()
            ->select('c.code', 'c.name', 'COUNT(p.id) AS cnt')
            ->from(PostalCode::class, 'p')
            ->join('p.country', 'c')
            ->groupBy('c.code', 'c.name')
            ->orderBy('c.name')
            ->getQuery()
            ->getArrayResult();
        $countryCode = strtoupper((string) $request->query->get('country', ''));
        $countryCode = in_array($countryCode, array_column($countries, 'code'), true) ? $countryCode : '';
        $type = in_array($request->query->get('art'), $types, true) ? (string) $request->query->get('art') : '';

        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('p', 'c')
            ->from(PostalCode::class, 'p')
            ->join('p.country', 'c');

        if ('' !== $countryCode) {
            $queryBuilder->andWhere('c.code = :country')->setParameter('country', $countryCode);
        }

        if ('' !== $search) {
            if (PostalCodeRangeFilter::apply($queryBuilder, 'p.plz', $search)) {
                // PLZ-Bereich, z. B. 33100-33104
            } elseif (ctype_digit($search)) {
                $queryBuilder->andWhere('p.plz LIKE :plz')->setParameter('plz', $search.'%');
            } else {
                $queryBuilder
                    ->andWhere('p.oname LIKE :text OR p.ortsteil LIKE :text OR p.gemeinde LIKE :text')
                    ->setParameter('text', '%'.addcslashes($search, '%_\\').'%');
            }
        }
        if ('' !== $state) {
            $queryBuilder->andWhere('p.bundesland = :state')->setParameter('state', $state);
        }
        if ('' !== $type) {
            $queryBuilder->andWhere('p.plzArt = :art')->setParameter('art', $type);
        }

        $filterParams = array_filter(['q' => $search, 'country' => $countryCode, 'state' => $state, 'art' => $type], static fn (string $value): bool => '' !== $value);

        $rows = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'country' => ['c.code', 'p.plz'],
                'plz' => ['c.code', 'p.plz'],
                'ort' => ['p.oname', 'p.plz'],
                'ortsteil' => 'p.ortsteil',
                'kreis' => 'p.kreis',
                'bundesland' => 'p.bundesland',
                'art' => 'p.plzArt',
            ],
            defaultSort: 'plz',
            tiebreakers: ['p.oname', 'p.ortsteil', 'p.id'],
            defaultPerPage: 50,
        ), $request, 'app_postal_code_index', $filterParams);

        return $this->render('postal_code/index.html.twig', [
            'rows' => $rows,
            'search' => $search,
            'countries' => $countries,
            'currentCountry' => $countryCode,
            'states' => $states,
            'currentState' => $state,
            'types' => $types,
            'currentType' => $type,
            // Stand der Daten (Herkunft des letzten Imports), z. B. DFBASIC_2026_m10.
            'source' => $this->entityManager->createQueryBuilder()->select('MAX(p.source)')->from(PostalCode::class, 'p')->getQuery()->getSingleScalarResult(),
            'total' => (int) $this->entityManager->createQueryBuilder()->select('COUNT(p.id)')->from(PostalCode::class, 'p')->getQuery()->getSingleScalarResult(),
        ]);
    }

    /**
     * PLZ-Abgleich: Zustell-PLZ ohne Verteilergebiet, PLZ in Verteilergebieten ohne Zustellung und – gegenüber einer
     * gesicherten Version – seitdem hinzugekommene bzw. weggefallene Zustell-PLZ (nur lesen).
     */
    #[Route('/check', name: 'app_postal_code_check', methods: ['GET'])]
    public function check(Request $request, PostalCodeCheck $check): Response
    {
        $versions = $check->versionsWithPostalCodes();
        $input = (string) $request->query->get('version', '');
        $since = null;
        foreach ($versions as $version) {
            if ($version->format('Y-m-d') === $input) {
                $since = $version;
            }
        }
        // Ohne Auswahl: gegenüber der neuesten Version mit gesicherten PLZ.
        if (null === $since && '' === $input && [] !== $versions) {
            $since = $versions[0];
        }

        return $this->render('postal_code/check.html.twig', [
            'results' => $check->check($since),
            'versions' => $versions,
            'since' => $since,
            'source' => $this->entityManager->createQueryBuilder()->select('MAX(p.source)')->from(PostalCode::class, 'p')->getQuery()->getSingleScalarResult(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function distinctValues(string $field): array
    {
        return array_values(array_filter(
            $this->entityManager->createQueryBuilder()
                ->select('DISTINCT '.$field)
                ->from(PostalCode::class, 'p')
                ->where($field.' IS NOT NULL')
                ->orderBy($field)
                ->getQuery()
                ->getSingleColumnResult(),
            static fn (mixed $value): bool => '' !== (string) $value,
        ));
    }
}

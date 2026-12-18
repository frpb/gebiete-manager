<?php

namespace App\Module\Country\Controller;

use App\Module\Country\Entity\Country;
use App\Module\Country\Form\CountryFormType;
use App\Module\Address\Entity\Address;
use App\Module\Zone\Entity\Zone;
use Doctrine\ORM\EntityManagerInterface;
use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_ZONE_EDIT')]
#[Route('/countries')]
final class CountryController extends AbstractListController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    #[Route('', name: 'app_country_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('c AS country')
            ->addSelect('(SELECT COUNT(z.id) FROM '.Zone::class.' z WHERE z.country = c) AS zoneCount')
            ->addSelect('(SELECT COUNT(a.id) FROM '.Address::class.' a WHERE a.country = c) AS addressCount')
            ->from(Country::class, 'c');

        $rows = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'code' => 'c.code',
                'name' => 'c.name',
                'plateCode' => 'c.plateCode',
                'active' => 'c.active',
                'zones' => 'zoneCount',
                'addresses' => 'addressCount',
            ],
            defaultSort: 'active',
            defaultDir: 'desc',
            tiebreakers: ['c.name', 'c.code'],
        ), $request, 'app_country_index');

        return $this->render('country/index.html.twig', [
            'rows' => $rows,
        ]);
    }

    #[Route('/new', name: 'app_country_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $country = new Country();
        $form = $this->createForm(CountryFormType::class, $country);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($country);
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Das Land %s wurde angelegt.', $country->getLabel()));

            return $this->redirectToList('app_country_index', $request);
        }

        return $this->render('country/form.html.twig', [
            'form' => $form,
            'country' => null,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{code}/edit', name: 'app_country_edit', requirements: ['code' => '[A-Z]{2}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $code): Response
    {
        $country = $this->findCountryOrFail($code);
        $form = $this->createForm(CountryFormType::class, $country, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Das Land %s wurde gespeichert.', $country->getLabel()));

            return $this->redirectToList('app_country_index', $request);
        }

        return $this->render('country/form.html.twig', [
            'form' => $form,
            'country' => $country,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{code}/delete', name: 'app_country_delete', requirements: ['code' => '[A-Z]{2}'], methods: ['POST'])]
    public function delete(Request $request, string $code): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $country = $this->findCountryOrFail($code);

        $zoneCount = $this->entityManager->getRepository(Zone::class)->count(['country' => $country]);
        $addressCount = $this->entityManager->getRepository(Address::class)->count(['country' => $country]);
        if ($zoneCount > 0 || $addressCount > 0) {
            $this->addFlash('danger', sprintf('Das Land %s wird noch von %d Zone(n) und %d Adresse(n) verwendet und kann nicht gelöscht werden. Es kann stattdessen deaktiviert werden.', $country->getLabel(), $zoneCount, $addressCount));

            return $this->redirectToList('app_country_index', $request);
        }

        $label = $country->getLabel();
        $this->entityManager->remove($country);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Das Land %s wurde gelöscht.', $label));

        return $this->redirectToList('app_country_index', $request);
    }

    private function findCountryOrFail(string $code): Country
    {
        $country = $this->entityManager->find(Country::class, $code);
        if (null === $country) {
            throw $this->createNotFoundException('Das Land wurde nicht gefunden.');
        }

        return $country;
    }
}

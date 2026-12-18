<?php

namespace App\Module\Product\Controller;

use App\Module\Listing\Controller\AbstractListController;
use App\Module\Listing\ListDefinition;
use App\Module\Partner\Entity\Partner;
use App\Module\Product\Entity\Product;
use App\Module\Product\Form\ProductFormType;
use App\Module\Zone\Service\ZoneVersionService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Pflege der Produkte (OEC08, OEC10 …). Welche Partner ein Produkt ausschließen, wird am Partner hinterlegt.
 */
#[IsGranted('ROLE_ZONE_EDIT')]
#[Route('/products')]
final class ProductController extends AbstractListController
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly ZoneVersionService $versionService,
    ) {
    }

    #[Route('', name: 'app_product_index', methods: ['GET'])]
    public function index(Request $request): Response
    {
        // Gesicherte Version: Produkte so, wie sie beim Anlegen der Version waren (nur lesen).
        $version = $this->versionService->resolveVersionParameter($request->query->get('version'));
        if (null !== $version) {
            $products = $this->entityManager->getConnection()->fetchAllAssociative(
                'SELECT v.ppv_prdcode AS code, v.ppv_name AS name, v.ppv_active AS active, v.ppv_sort AS sort,
                        (SELECT COUNT(*) FROM srel_partner_version p WHERE p.pve_valid_to = v.ppv_valid_to AND FIND_IN_SET(v.ppv_prdcode, p.pve_excluded_products)) AS partnerCount
                 FROM sprd_product_version v WHERE v.ppv_valid_to = ? ORDER BY v.ppv_sort, v.ppv_prdcode',
                [$version->format('Y-m-d')],
            );

            return $this->render('product/version.html.twig', [
                'products' => $products,
                'versions' => $this->versionService->listVersions(),
                'currentVersion' => $version,
            ]);
        }

        // Anzahl Partner, die das Produkt ausschließen.
        $queryBuilder = $this->entityManager->createQueryBuilder()
            ->select('p AS product')
            ->addSelect('(SELECT COUNT(r.id) FROM '.Partner::class.' r JOIN r.excludedProducts rp WHERE rp = p) AS partnerCount')
            ->from(Product::class, 'p');

        $rows = $this->paginate($queryBuilder, new ListDefinition(
            sortable: [
                'sort' => 'p.sortOrder',
                'code' => 'p.code',
                'name' => 'p.name',
                'active' => 'p.active',
                'partners' => 'partnerCount',
            ],
            defaultSort: 'sort',
            tiebreakers: ['p.code'],
        ), $request, 'app_product_index');

        return $this->render('product/index.html.twig', [
            'rows' => $rows,
            'versions' => $this->versionService->listVersions(),
            'currentVersion' => null,
        ]);
    }

    #[Route('/new', name: 'app_product_new', methods: ['GET', 'POST'])]
    public function new(Request $request): Response
    {
        $product = new Product();
        $form = $this->createForm(ProductFormType::class, $product);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->persist($product);
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Das Produkt %s wurde angelegt.', $product->getLabel()));

            return $this->redirectToList('app_product_index', $request);
        }

        return $this->render('product/form.html.twig', [
            'form' => $form,
            'product' => null,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    #[Route('/{code}/edit', name: 'app_product_edit', requirements: ['code' => '[A-Z0-9]{1,10}'], methods: ['GET', 'POST'])]
    public function edit(Request $request, string $code): Response
    {
        $product = $this->findProductOrFail($code);
        $form = $this->createForm(ProductFormType::class, $product, ['is_edit' => true]);
        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $this->entityManager->flush();

            $this->addFlash('success', sprintf('Das Produkt %s wurde gespeichert.', $product->getLabel()));

            return $this->redirectToList('app_product_index', $request);
        }

        return $this->render('product/form.html.twig', [
            'form' => $form,
            'product' => $product,
        ], new Response(status: $form->isSubmitted() ? 422 : 200));
    }

    /**
     * Löscht das Produkt; der Produktausschluss bei den Partnern entfällt dabei (Bestätigung nennt die Anzahl).
     */
    #[Route('/{code}/delete', name: 'app_product_delete', requirements: ['code' => '[A-Z0-9]{1,10}'], methods: ['POST'])]
    public function delete(Request $request, string $code): Response
    {
        if (!$this->isCsrfTokenValid('submit', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Das Formular ist abgelaufen. Bitte erneut versuchen.');
        }

        $product = $this->findProductOrFail($code);
        $label = $product->getLabel();

        // Zonen (Produktausschluss) verweisen fest auf das Produkt: solange es dort steht, nicht löschbar.
        $zoneCount = (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM szon_zone_product WHERE zzp_prdcode = ?', [$product->getCode()]);
        if ($zoneCount > 0) {
            $this->addFlash('danger', sprintf('Das Produkt %s steht noch in %d Zone(n) mit Produktausschluss (auch in gesicherten Versionen) und kann nicht gelöscht werden.', $label, $zoneCount));

            return $this->redirectToList('app_product_index', $request);
        }
        $postalZoneCount = (int) $this->entityManager->getConnection()->fetchOne('SELECT COUNT(*) FROM spzo_postal_zone_product WHERE pzp_prdcode = ?', [$product->getCode()]);
        if ($postalZoneCount > 0) {
            $this->addFlash('danger', sprintf('Das Produkt %s steht noch in %d Zeile(n) der PLZ-Zuordnung (Produktausschluss) und kann nicht gelöscht werden.', $label, $postalZoneCount));

            return $this->redirectToList('app_product_index', $request);
        }

        // Ausschlüsse ausdrücklich entfernen (zusätzlich zu ON DELETE CASCADE in der Datenbank).
        $this->entityManager->getConnection()->executeStatement('DELETE FROM srel_partner_product WHERE rpp_prdcode = ?', [$product->getCode()]);
        $this->entityManager->remove($product);
        $this->entityManager->flush();

        $this->addFlash('success', sprintf('Das Produkt %s wurde gelöscht.', $label));

        return $this->redirectToList('app_product_index', $request);
    }

    private function findProductOrFail(string $code): Product
    {
        return $this->entityManager->find(Product::class, $code) ?? throw $this->createNotFoundException('Das Produkt wurde nicht gefunden.');
    }
}

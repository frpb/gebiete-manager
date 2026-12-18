<?php

namespace App\Module\Listing\Controller;

use App\Module\Listing\ListDefinition;
use App\Module\Listing\ListPaginator;
use App\Module\Listing\ListState;
use App\Module\Listing\PaginatedList;
use Doctrine\ORM\QueryBuilder;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Basis für Controller mit sortierbarer, serverseitig geblätterter Liste.
 *
 * In der Liste:
 *   $partners = $this->paginate($qb, $definition, $request, 'app_partner_index');
 *
 * Im Template (templates/macros/listing.html.twig):
 *   {{ listing.th(partners, 'name', 'Name') }} … {{ listing.pager(partners) }}
 *
 * Nach Speichern/Löschen zurück auf dieselbe Seite/Sortierung:
 *   return $this->redirectToList('app_partner_index', $request);
 */
abstract class AbstractListController extends AbstractController
{
    public static function getSubscribedServices(): array
    {
        return array_merge(parent::getSubscribedServices(), [
            ListPaginator::class => ListPaginator::class,
        ]);
    }

    /**
     * @param array<string, mixed> $routeParams Filter-Parameter, die beim Sortieren/Blättern erhalten bleiben
     */
    protected function paginate(
        QueryBuilder $queryBuilder,
        ListDefinition $definition,
        Request $request,
        string $route,
        array $routeParams = [],
    ): PaginatedList {
        return $this->container->get(ListPaginator::class)->paginate($queryBuilder, $definition, $request, $route, $routeParams);
    }

    /**
     * Seite, Seitengröße und Sortierung aus der aktuellen URL (für Redirects und Links).
     *
     * @return array<string, string>
     */
    protected function listQuery(Request $request): array
    {
        return ListState::extractQuery($request);
    }

    /**
     * @param array<string, mixed> $params Zusätzliche Route-Parameter (z. B. Filter)
     */
    protected function redirectToList(string $route, Request $request, array $params = []): RedirectResponse
    {
        return $this->redirectToRoute($route, array_merge($this->listQuery($request), $params));
    }
}

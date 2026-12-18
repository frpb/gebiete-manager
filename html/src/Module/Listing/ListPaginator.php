<?php

namespace App\Module\Listing;

use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Tools\Pagination\Paginator;
use Symfony\Component\HttpFoundation\Request;

/**
 * Sortiert und blättert einen QueryBuilder serverseitig (LIMIT/OFFSET + COUNT-Abfrage).
 */
final class ListPaginator
{
    /**
     * @param array<string, mixed> $routeParams Parameter, die in Sortier- und Pager-Links erhalten bleiben (Filter)
     */
    public function paginate(
        QueryBuilder $queryBuilder,
        ListDefinition $definition,
        Request $request,
        string $route,
        array $routeParams = [],
    ): PaginatedList {
        $state = ListState::fromRequest($request, $definition);

        $queryBuilder->resetDQLPart('orderBy');
        $used = [];
        foreach ($definition->sortable[$state->sort] as $expression) {
            $queryBuilder->addOrderBy($expression, strtoupper($state->dir));
            $used[] = $expression;
        }
        foreach ($definition->tiebreakers as $expression) {
            if (!in_array($expression, $used, true)) {
                $queryBuilder->addOrderBy($expression, 'ASC');
            }
        }

        $query = $queryBuilder->getQuery();
        $paginator = new Paginator($query, $definition->fetchJoinCollection);
        $total = count($paginator);

        // Seite hinter dem Ende (z. B. nach Löschen des letzten Eintrags) => letzte vorhandene Seite.
        $pageCount = max(1, (int) ceil($total / $state->perPage));
        if ($state->page > $pageCount) {
            $state = $state->withPage($pageCount);
        }

        $query->setFirstResult(($state->page - 1) * $state->perPage)->setMaxResults($state->perPage);

        return new PaginatedList(
            iterator_to_array($paginator, false),
            $total,
            $state,
            $definition,
            $route,
            $routeParams,
        );
    }
}

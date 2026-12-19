<?php

namespace App\Module\Listing;

/**
 * Eine Seite einer Liste samt allem, was Spaltenköpfe und Pager zum Verlinken brauchen.
 *
 * @template T
 *
 * @implements \IteratorAggregate<int, T>
 */
final class PaginatedList implements \IteratorAggregate, \Countable
{
    /**
     * @param list<T>              $items
     * @param array<string, mixed> $routeParams Weitere Parameter der Listen-Route (z. B. Filter), bleiben beim Blättern erhalten
     */
    public function __construct(
        private readonly array $items,
        private readonly int $total,
        private readonly ListState $state,
        private readonly ListDefinition $definition,
        private readonly string $route,
        private readonly array $routeParams = [],
    ) {
    }

    /** @return list<T> */
    public function getItems(): array
    {
        return $this->items;
    }

    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->items);
    }

    /** Anzahl der Einträge auf dieser Seite. */
    public function count(): int
    {
        return count($this->items);
    }

    /** Anzahl aller Einträge über alle Seiten. */
    public function getTotal(): int
    {
        return $this->total;
    }

    public function getPage(): int
    {
        return $this->state->page;
    }

    public function getPerPage(): int
    {
        return $this->state->perPage;
    }

    public function getPageCount(): int
    {
        return max(1, (int) ceil($this->total / $this->state->perPage));
    }

    public function getFirstIndex(): int
    {
        return 0 === $this->total ? 0 : ($this->state->page - 1) * $this->state->perPage + 1;
    }

    public function getLastIndex(): int
    {
        return 0 === $this->total ? 0 : $this->getFirstIndex() + count($this->items) - 1;
    }

    public function getSort(): string
    {
        return $this->state->sort;
    }

    public function getDir(): string
    {
        return $this->state->dir;
    }

    public function isSortable(string $key): bool
    {
        return $this->definition->isSortable($key);
    }

    public function getRoute(): string
    {
        return $this->route;
    }

    /** @return list<int> */
    public function getPerPageOptions(): array
    {
        return ListDefinition::PER_PAGE_OPTIONS;
    }

    /**
     * Seitennummern für den Pager; null steht für eine Lücke („…“).
     *
     * @return list<int|null>
     */
    public function getPageRange(int $around = 4): array
    {
        $last = $this->getPageCount();
        $current = $this->state->page;
        $pages = [];
        $previous = 0;
        // Immer gleich viele Nummern um die aktuelle Seite (am Anfang/Ende wird das Fenster verschoben).
        $width = 2 * $around + 1;
        $start = max(1, min($current - $around, $last - $width + 1));
        $end = min($last, $start + $width - 1);

        for ($page = 1; $page <= $last; ++$page) {
            if (1 === $page || $last === $page || ($page >= $start && $page <= $end)) {
                if ($page - $previous > 1) {
                    $pages[] = null;
                }
                $pages[] = $page;
                $previous = $page;
            }
        }

        return $pages;
    }

    /**
     * Route-Parameter für einen Link auf diese Liste. Vorgabewerte werden weggelassen, damit die
     * URLs kurz bleiben; ein Override mit null entfernt einen Parameter.
     *
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    public function params(array $overrides = []): array
    {
        $state = [
            'sort' => $this->state->sort,
            'dir' => $this->state->dir,
            'limit' => $this->state->perPage,
            'page' => $this->state->page,
        ];
        $params = array_merge($this->routeParams, $state, $overrides);

        $isDefaultSort = ($params['sort'] ?? $this->definition->defaultSort) === $this->definition->defaultSort;
        if ($isDefaultSort) {
            unset($params['sort']);
            if (($params['dir'] ?? $this->definition->defaultDir) === $this->definition->defaultDir) {
                unset($params['dir']);
            }
        } elseif ('asc' === ($params['dir'] ?? null)) {
            unset($params['dir']);
        }
        if ((int) ($params['limit'] ?? 0) === $this->definition->defaultPerPage) {
            unset($params['limit']);
        }
        if (1 === (int) ($params['page'] ?? 1)) {
            unset($params['page']);
        }

        return array_filter($params, static fn (mixed $value): bool => null !== $value);
    }
}

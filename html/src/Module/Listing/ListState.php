<?php

namespace App\Module\Listing;

use Symfony\Component\HttpFoundation\Request;

/**
 * Seite, Seitengröße und Sortierung einer Liste, gelesen aus ?page=&limit=&sort=&dir=.
 * Ungültige Werte fallen still auf die Vorgaben der ListDefinition zurück.
 */
final class ListState
{
    /** Query-Parameter, die den Listenzustand bilden. */
    public const QUERY_KEYS = ['page', 'limit', 'sort', 'dir'];

    public function __construct(
        public readonly int $page,
        public readonly int $perPage,
        public readonly string $sort,
        public readonly string $dir,
    ) {
    }

    public static function fromRequest(Request $request, ListDefinition $definition): self
    {
        $query = $request->query;

        $sort = (string) $query->get('sort', '');
        $dir = strtolower((string) $query->get('dir', ''));
        if (!$definition->isSortable($sort)) {
            $sort = $definition->defaultSort;
            $dir = in_array($dir, ['asc', 'desc'], true) ? $dir : $definition->defaultDir;
        } elseif (!in_array($dir, ['asc', 'desc'], true)) {
            $dir = $sort === $definition->defaultSort ? $definition->defaultDir : 'asc';
        }

        $perPage = $query->getInt('limit', $definition->defaultPerPage);
        if (!in_array($perPage, ListDefinition::PER_PAGE_OPTIONS, true)) {
            $perPage = $definition->defaultPerPage;
        }

        return new self(max(1, $query->getInt('page', 1)), $perPage, $sort, $dir);
    }

    public function withPage(int $page): self
    {
        return new self(max(1, $page), $this->perPage, $this->sort, $this->dir);
    }

    /**
     * Listenzustand aus einem Request, z. B. um nach Speichern/Löschen auf dieselbe Seite zurückzuleiten.
     *
     * @return array<string, string>
     */
    public static function extractQuery(Request $request): array
    {
        $params = [];
        foreach (self::QUERY_KEYS as $key) {
            $value = $request->query->get($key);
            if (is_scalar($value) && '' !== (string) $value) {
                $params[$key] = (string) $value;
            }
        }

        return $params;
    }
}

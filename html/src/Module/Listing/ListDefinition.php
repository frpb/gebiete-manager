<?php

namespace App\Module\Listing;

/**
 * Beschreibt, wie eine Liste sortiert und geblättert werden darf.
 *
 * Beispiel:
 *   new ListDefinition(
 *       sortable: ['name' => 'p.name', 'address' => ['bc.code', 'b.postcode']],
 *       defaultSort: 'name',
 *       tiebreakers: ['p.id'],
 *   )
 *
 * Nur die hier genannten Schlüssel sind per URL (?sort=) erlaubt; der Wert ist ein oder mehrere
 * DQL-Ausdrücke, die in der gewählten Richtung sortiert werden. Tiebreaker werden immer aufsteigend
 * angehängt, damit die Reihenfolge über Seiten hinweg stabil bleibt.
 */
final class ListDefinition
{
    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    /** @var array<string, list<string>> */
    public readonly array $sortable;

    /**
     * @param array<string, string|list<string>> $sortable    Schlüssel => DQL-Ausdruck(e)
     * @param list<string>                       $tiebreakers Immer aufsteigend angehängte Ausdrücke
     */
    public function __construct(
        array $sortable,
        public readonly string $defaultSort,
        public readonly string $defaultDir = 'asc',
        public readonly array $tiebreakers = [],
        public readonly int $defaultPerPage = 25,
        /** true, wenn die Abfrage eine Collection (OneToMany/ManyToMany) per Join lädt. */
        public readonly bool $fetchJoinCollection = false,
    ) {
        $this->sortable = array_map(static fn (string|array $expr): array => (array) $expr, $sortable);

        if (!isset($this->sortable[$defaultSort])) {
            throw new \InvalidArgumentException(sprintf('Die Standardsortierung "%s" ist keine sortierbare Spalte.', $defaultSort));
        }
        if (!in_array($defaultDir, ['asc', 'desc'], true)) {
            throw new \InvalidArgumentException('Die Sortierrichtung muss "asc" oder "desc" sein.');
        }
        if (!in_array($defaultPerPage, self::PER_PAGE_OPTIONS, true)) {
            throw new \InvalidArgumentException(sprintf('Einträge pro Seite müssen einer von %s sein.', implode(', ', self::PER_PAGE_OPTIONS)));
        }
    }

    public function isSortable(string $key): bool
    {
        return isset($this->sortable[$key]);
    }
}

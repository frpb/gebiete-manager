<?php

namespace App\Module\Listing;

use Doctrine\ORM\QueryBuilder;
use Symfony\Component\HttpFoundation\Request;

/**
 * PLZ-Suchfeld (?zip=) der Listen "PLZ-Bereiche" und "Internationale Zonen".
 *
 * "12345" sucht genau diese PLZ, "123" alle PLZ, die mit 123 beginnen, "12000-12999" (auch "–" oder "bis") den
 * Bereich; die Reihenfolge von und bis ist egal. Treffer sind alle Bereiche, die die Suche berühren; Bereiche ohne
 * PLZ gelten für das ganze Land und bleiben sichtbar.
 */
final class ZipSearch
{
    public const PARAM = 'zip';

    /** Eingabe des Suchfelds (getrimmt). */
    public static function input(Request $request): string
    {
        return trim((string) $request->query->get(self::PARAM, ''));
    }

    /**
     * Suche als [von, bis, Länge der Eingabe] für einen Textvergleich, sonst null (leer oder ungültig).
     * Das Ende wird mit 9 aufgefüllt, damit auch kürzere Eingaben ihren ganzen Bereich treffen.
     *
     * @return array{0: string, 1: string, 2: int}|null
     */
    public static function resolve(Request $request): ?array
    {
        $input = strtoupper(self::input($request));
        if ('' === $input) {
            return null;
        }
        $parts = preg_split('/\s*(?:-|–|BIS)\s*/u', $input, 2);
        $from = preg_replace('/\s+/', '', $parts[0]);
        $to = preg_replace('/\s+/', '', $parts[1] ?? $parts[0]);
        if ('' === $from || '' === $to || !preg_match('/^[A-Z0-9]+$/', $from.$to)) {
            return null;
        }
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }

        return [$from, str_pad($to, 10, '9'), max(strlen($from), strlen($to))];
    }

    /** Wert für die Filter-Parameter (Links, Pager, Redirects): die Eingabe, wenn sie gültig ist, sonst null. */
    public static function param(Request $request): ?string
    {
        return null !== self::resolve($request) ? self::input($request) : null;
    }

    /** Schränkt die Abfrage auf Bereiche ein, die die Suche berühren ($alias.zipFrom / $alias.zipTo). */
    public static function apply(QueryBuilder $queryBuilder, Request $request, string $alias = 'z'): void
    {
        $search = self::resolve($request);
        if (null === $search) {
            return;
        }
        // PLZ werden als Text verglichen. Bereiche mit kürzeren PLZ als die Eingabe (z. B. vierstellige in AT bei
        // der Suche nach 80331) passen nicht, sonst träfe "80331" auch 7800–8099.
        $queryBuilder
            ->andWhere(sprintf(
                '%1$s.zipFrom IS NULL OR (%1$s.zipFrom <= :zipSearchTo AND COALESCE(%1$s.zipTo, %1$s.zipFrom) >= :zipSearchFrom'
                .' AND LENGTH(COALESCE(%1$s.zipTo, %1$s.zipFrom)) >= :zipSearchLength)',
                $alias,
            ))
            ->setParameter('zipSearchFrom', $search[0])
            ->setParameter('zipSearchTo', $search[1])
            ->setParameter('zipSearchLength', $search[2]);
    }
}

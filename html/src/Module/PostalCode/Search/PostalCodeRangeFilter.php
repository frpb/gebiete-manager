<?php

namespace App\Module\PostalCode\Search;

use Doctrine\ORM\QueryBuilder;

/**
 * Suche nach einem PLZ-Bereich "von-bis", z. B. 33100-33104 (beide Grenzen einschließlich), für die Suchfelder der
 * Postleitzahlen und der PLZ-Zuordnung.
 *
 * - Kürzere Angaben gelten als Anfang: 33-35 = 33000 … 35999.
 * - Vertauschte Grenzen werden gedreht; Leerzeichen und Gedankenstrich sind erlaubt ("33100 – 33104").
 * - Nur PLZ, die mindestens so lang sind wie die Grenzen (sonst läge z. B. AT 1010 zwischen 10000 und 20000).
 */
final class PostalCodeRangeFilter
{
    /**
     * @param string $field DQL-Feld, z. B. p.plz
     *
     * @return bool false, wenn $search kein Bereich ist (dann nichts geändert)
     */
    public static function apply(QueryBuilder $queryBuilder, string $field, string $search): bool
    {
        if (1 !== preg_match('/^(\d+)\s*[-–]\s*(\d+)$/u', trim($search), $range)) {
            return false;
        }
        $length = max(\strlen($range[1]), \strlen($range[2]));
        [$from, $to] = strcmp(str_pad($range[1], $length, '0'), str_pad($range[2], $length, '0')) <= 0
            ? [$range[1], $range[2]]
            : [$range[2], $range[1]];

        $queryBuilder
            ->andWhere(sprintf('LENGTH(%s) >= :plzRangeLength', $field))
            ->andWhere(sprintf('SUBSTRING(%s, 1, %d) >= :plzRangeFrom', $field, \strlen($from)))
            ->andWhere(sprintf('SUBSTRING(%s, 1, %d) <= :plzRangeTo', $field, \strlen($to)))
            ->setParameter('plzRangeLength', $length)
            ->setParameter('plzRangeFrom', $from)
            ->setParameter('plzRangeTo', $to);

        return true;
    }
}

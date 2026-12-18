<?php

namespace App\Module\PostalZone\Service;

use App\Module\Distance\Service\DistanceApiClient;
use App\Module\Distance\Service\DistanceApiException;
use Doctrine\DBAL\Connection;

/**
 * Entfernung je Zeile der PLZ-Zuordnung: vom zustellenden Partner (Verteilergebiet Zustellung) zur Empfangs-PLZ.
 *
 *  - Abgangsort: Land + PLZ der Lieferanschrift des Partners, ohne Lieferanschrift die der Rechnungsanschrift.
 *  - Empfang: Land + PLZ der Zeile. Die Entfernung hängt an der PLZ; der Geo-Service verlangt zusätzlich einen Ort
 *    (Ort der Partneranschrift bzw. erster Ort der PLZ), die Distance-API des OSL-Clearings nicht.
 *  - Jede Strecke (Land/PLZ → Land/PLZ) wird nur einmal abgefragt und in sdis_distance zwischengespeichert;
 *    "Daten holen" oder ein Partnerwechsel übernehmen vorhandene Strecken ohne neue Abfrage.
 */
final class PostalZoneDistance
{
    public function __construct(
        private readonly Connection $connection,
        private readonly DistanceApiClient $client,
    ) {
    }

    /**
     * Deutsche Zone aus der Entfernung (wie im OSL-Clearing): über 100 km = 5, über 80 = 4, über 50 = 3, über 30 = 2, sonst 1.
     */
    public static function zoneFor(?int $km): ?int
    {
        return match (true) {
            null === $km => null,
            $km > 100 => 5,
            $km > 80 => 4,
            $km > 50 => 3,
            $km > 30 => 2,
            default => 1,
        };
    }

    public function isConfigured(): bool
    {
        return $this->client->isConfigured();
    }

    /**
     * Strecken der PLZ-Zuordnung (eines Landes oder aller) mit ihrem Stand im Zwischenspeicher.
     *
     * @return array{routes: int, cached: int, missing: int, withoutOrigin: int, oldest: ?string}
     */
    public function status(?string $country = null): array
    {
        [$where, $params] = $this->countryFilter($country);
        $row = $this->connection->fetchAssociative(
            'SELECT COUNT(*) AS routes, SUM(d.dis_fetched_at IS NOT NULL) AS cached, SUM(r.from_plz IS NULL) AS without_origin,
                    MIN(d.dis_fetched_at) AS oldest
             FROM ('.$this->routesSql($where).') r
             LEFT JOIN sdis_distance d ON d.dis_from_cntcode = r.from_cntcode AND d.dis_from_plz = r.from_plz
                                      AND d.dis_to_cntcode = r.to_cntcode AND d.dis_to_plz = r.to_plz',
            $params,
        );
        $routes = (int) $row['routes'];
        $without = (int) $row['without_origin'];

        return ['routes' => $routes - $without, 'cached' => (int) $row['cached'], 'missing' => $routes - $without - (int) $row['cached'], 'withoutOrigin' => $without, 'oldest' => $row['oldest'] ?? null];
    }

    /**
     * Fehlende Strecken bei der Distance-API abfragen (höchstens $limit, höchstens $seconds Sekunden lang) und danach
     * alle Zeilen aus dem Zwischenspeicher aktualisieren.
     *
     * $refreshBefore: auch gespeicherte Strecken neu abfragen, die vor diesem Zeitpunkt abgefragt wurden (für "alle neu
     * abfragen" in mehreren Durchgängen: jede Strecke nur einmal). Bis zur neuen Abfrage bleibt der alte Wert stehen.
     * $progress wird nach jeder Abfrage aufgerufen; gibt er false zurück, wird abgebrochen (stopped = true).
     *
     * @return array{fetched: int, failed: int, remaining: int, updated: int, error: ?string, examples: list<string>, stopped: bool}
     */
    public function fetch(?string $country = null, ?int $limit = null, ?float $seconds = null, ?\DateTimeInterface $refreshBefore = null, int $delayMs = 0, ?callable $progress = null): array
    {
        [$where, $params] = $this->countryFilter($country);
        $sql = 'SELECT r.from_cntcode, r.from_plz, r.from_ort, r.to_cntcode, r.to_plz, r.to_ort FROM ('.$this->routesSql($where).') r
                LEFT JOIN sdis_distance d ON d.dis_from_cntcode = r.from_cntcode AND d.dis_from_plz = r.from_plz
                                         AND d.dis_to_cntcode = r.to_cntcode AND d.dis_to_plz = r.to_plz
                WHERE r.from_plz IS NOT NULL AND (d.dis_fetched_at IS NULL'.(null !== $refreshBefore ? ' OR d.dis_fetched_at < ?' : '').')
                ORDER BY r.to_cntcode, r.to_plz, r.from_plz';
        if (null !== $refreshBefore) {
            $params[] = $refreshBefore->format('Y-m-d H:i:s');
        }
        $routes = $this->connection->fetchAllAssociative($sql, $params);

        $started = microtime(true);
        $result = ['fetched' => 0, 'failed' => 0, 'remaining' => count($routes), 'updated' => 0, 'error' => null, 'examples' => [], 'stopped' => false];
        foreach ($routes as $route) {
            if ((null !== $limit && $result['fetched'] + $result['failed'] >= $limit) || (null !== $seconds && microtime(true) - $started >= $seconds)) {
                break;
            }
            try {
                $answer = $this->client->distance($route['from_cntcode'], $route['from_plz'], $route['to_cntcode'], $route['to_plz'], $route['from_ort'], $route['to_ort']);
            } catch (DistanceApiException $exception) {
                $result['error'] = $exception->getMessage();
                break;
            }
            $this->connection->executeStatement(
                'REPLACE INTO sdis_distance (dis_from_cntcode, dis_from_plz, dis_to_cntcode, dis_to_plz, dis_km, dis_error, dis_fetched_at) VALUES (?, ?, ?, ?, ?, ?, NOW())',
                [$route['from_cntcode'], $route['from_plz'], $route['to_cntcode'], $route['to_plz'], $answer['km'], $answer['error']],
            );
            null !== $answer['km'] ? ++$result['fetched'] : ++$result['failed'];
            if (null === $answer['km'] && count($result['examples']) < 5) {
                $result['examples'][] = sprintf('%s %s → %s %s: %s', $route['from_cntcode'], $route['from_plz'], $route['to_cntcode'], $route['to_plz'], $answer['error']);
            }
            --$result['remaining'];
            if (null !== $progress && false === $progress($result)) {
                $result['stopped'] = true;
                break;
            }
            if ($delayMs > 0) {
                usleep($delayMs * 1000);
            }
        }
        $result['updated'] = $this->applyCached($country);

        return $result;
    }

    /**
     * Entfernungen aus dem Zwischenspeicher in die Zeilen übernehmen (ohne API-Abfrage), z. B. nach "Daten holen".
     *
     * @return int Anzahl geänderter Zeilen
     */
    public function applyCached(?string $country = null): int
    {
        [$where, $params] = $this->countryFilter($country);

        return (int) $this->connection->executeStatement(
            'UPDATE spzo_postal_zone z
             LEFT JOIN srel_partner p ON p.rel_id = z.pzo_delivery_relid
             LEFT JOIN sadr_address a ON a.adr_adrid = COALESCE(p.rel_delivery_adrid, p.rel_billing_adrid)
             LEFT JOIN sdis_distance d ON d.dis_from_cntcode = a.adr_cntcode AND d.dis_from_plz = a.adr_postcode
                                      AND d.dis_to_cntcode = z.pzo_cntcode AND d.dis_to_plz = z.pzo_plz
             SET z.pzo_distance_km = d.dis_km,
                 z.pzo_distance_from = IF(a.adr_postcode IS NULL OR a.adr_postcode = \'\', NULL, CONCAT(a.adr_cntcode, \' \', a.adr_postcode))
             WHERE '.$where,
            $params,
        );
    }

    /**
     * Strecken je Zeile: Abgangsort des zustellenden Partners → Land/PLZ der Zeile, je Strecke einmal. Die Orte
     * (Ort der Partneranschrift, erster Ort der PLZ) braucht nur der Geo-Service; die Entfernung hängt an der PLZ.
     */
    private function routesSql(string $where): string
    {
        return 'SELECT a.adr_cntcode AS from_cntcode, NULLIF(a.adr_postcode, \'\') AS from_plz, MIN(a.adr_location) AS from_ort,
                       z.pzo_cntcode AS to_cntcode, z.pzo_plz AS to_plz, MIN(z.pzo_ort) AS to_ort
                FROM spzo_postal_zone z
                JOIN srel_partner p ON p.rel_id = z.pzo_delivery_relid
                LEFT JOIN sadr_address a ON a.adr_adrid = COALESCE(p.rel_delivery_adrid, p.rel_billing_adrid)
                WHERE '.$where.'
                GROUP BY a.adr_cntcode, NULLIF(a.adr_postcode, \'\'), z.pzo_cntcode, z.pzo_plz';
    }

    /** @return array{0: string, 1: list<string>} */
    private function countryFilter(?string $country): array
    {
        return null === $country || '' === $country ? ['1 = 1', []] : ['z.pzo_cntcode = ?', [$country]];
    }
}

<?php

namespace App\Module\PostalCode\Service;

use App\Module\PostalZone\Service\PostalZoneTakeover;
use App\Module\Zone\Export\TflowGebieteExport;
use Doctrine\DBAL\Connection;

/**
 * PLZ-Abgleich nach einem Import der Postleitzahlen, je Land mit Zustell-PLZ:
 *   - "ohne Gebiet": Zustell-PLZ, die in keinem Verteilergebiet (Zonentyp OSL-V-GEB, aktueller Stand) liegen,
 *     z. B. neue PLZ der Post – per PLZ-Zuordnung ("Daten holen", Partner eintragen, "Daten schreiben") aufnehmen;
 *   - "keine Zustell-PLZ mehr": PLZ in Verteilergebieten, die keine Zustell-PLZ sind (weggefallen oder umgewidmet) –
 *     verschwinden beim nächsten "Daten holen" / "Daten schreiben";
 *   - optional gegenüber einer gesicherten Version (spst_postal_code_version): seitdem hinzugekommene und
 *     weggefallene Zustell-PLZ.
 * Nur lesen, ändert nichts.
 */
final class PostalCodeCheck
{
    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * Versionen, zu denen die Zustell-PLZ gesichert sind (neueste zuerst).
     *
     * @return list<\DateTimeImmutable>
     */
    public function versionsWithPostalCodes(): array
    {
        try {
            $dates = $this->connection->fetchFirstColumn('SELECT DISTINCT pcv_valid_to FROM spst_postal_code_version ORDER BY pcv_valid_to DESC');
        } catch (\Throwable) {
            return []; // Tabelle fehlt noch (Migration nicht gelaufen).
        }

        return array_map(static fn (mixed $date): \DateTimeImmutable => new \DateTimeImmutable((string) $date), $dates);
    }

    /**
     * @return list<array{country: string, deliveryCount: int, withoutZone: list<array{from: string, to: string, name: string}>, withoutZoneCount: int,
     *                    notDelivery: list<array{from: string, to: string, name: string}>, notDeliveryCount: int,
     *                    added: ?list<array{from: string, to: string, name: string}>, addedCount: int,
     *                    removed: ?list<array{from: string, to: string, name: string}>, removedCount: int}>
     */
    public function check(?\DateTimeImmutable $since = null): array
    {
        $delivery = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT pst_cntcode AS country, pst_plz AS plz, MIN(pst_oname) AS name FROM spst_postal_code
             WHERE pst_plz_art LIKE ? GROUP BY pst_cntcode, pst_plz',
            [PostalZoneTakeover::DELIVERY_ART_PREFIX.'%'],
        ) as $row) {
            $delivery[(string) $row['country']][(string) $row['plz']] = (string) $row['name'];
        }
        // Alle PLZ der Post (auch Postfach, Großempfänger …) für den Ortsnamen weggefallener Zustell-PLZ.
        $allNames = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT pst_cntcode AS country, pst_plz AS plz, MIN(pst_oname) AS name FROM spst_postal_code GROUP BY pst_cntcode, pst_plz',
        ) as $row) {
            $allNames[(string) $row['country']][(string) $row['plz']] = (string) $row['name'];
        }

        $zoned = [];
        foreach ($this->connection->iterateAssociative(
            'SELECT zon_cntcode AS country, zon_zip_from AS zip_from, zon_zip_to AS zip_to FROM szon_zone WHERE zon_ztyid = ? AND zon_valid_to IS NULL',
            [TflowGebieteExport::ZONE_TYPE],
        ) as $row) {
            $country = (string) $row['country'];
            if (!isset($delivery[$country])) {
                continue;
            }
            foreach (self::expand((string) $row['zip_from'], (string) ($row['zip_to'] ?? $row['zip_from'])) as $plz) {
                $zoned[$country][$plz] = true;
            }
        }

        $version = null;
        if (null !== $since) {
            $version = [];
            foreach ($this->connection->iterateAssociative(
                'SELECT pcv_cntcode AS country, pcv_plz AS plz, MIN(pcv_oname) AS name FROM spst_postal_code_version WHERE pcv_valid_to = ? GROUP BY pcv_cntcode, pcv_plz',
                [$since->format('Y-m-d')],
            ) as $row) {
                $version[(string) $row['country']][(string) $row['plz']] = (string) $row['name'];
            }
        }

        $result = [];
        $countries = array_keys($delivery + ($version ?? []));
        sort($countries);
        foreach ($countries as $country) {
            $current = $delivery[$country] ?? [];
            $zones = $zoned[$country] ?? [];
            $withoutZone = array_diff_key($current, $zones);
            $notDelivery = [];
            foreach (array_diff_key($zones, $current) as $plz => $unused) {
                $notDelivery[(string) $plz] = $allNames[$country][(string) $plz] ?? $version[$country][(string) $plz] ?? '';
            }
            $added = null === $version ? null : array_diff_key($current, $version[$country] ?? []);
            $removed = null === $version ? null : array_diff_key($version[$country] ?? [], $current);
            $result[] = [
                'country' => $country,
                'deliveryCount' => \count($current),
                'withoutZone' => self::ranges($withoutZone),
                'withoutZoneCount' => \count($withoutZone),
                'notDelivery' => self::ranges($notDelivery),
                'notDeliveryCount' => \count($notDelivery),
                'added' => null === $added ? null : self::ranges($added),
                'addedCount' => \count($added ?? []),
                'removed' => null === $removed ? null : self::ranges($removed),
                'removedCount' => \count($removed ?? []),
            ];
        }

        return $result;
    }

    /**
     * Alle PLZ eines Bereichs (gleich lange Ziffernfolgen), sonst nur Anfang und Ende.
     *
     * @return list<string>
     */
    private static function expand(string $from, string $to): array
    {
        if ($from === $to || !ctype_digit($from) || !ctype_digit($to) || \strlen($from) !== \strlen($to) || (int) $to < (int) $from) {
            return array_values(array_unique([$from, $to]));
        }
        $length = \strlen($from);
        $list = [];
        for ($number = (int) $from; $number <= (int) $to; ++$number) {
            $list[] = str_pad((string) $number, $length, '0', \STR_PAD_LEFT);
        }

        return $list;
    }

    /**
     * Fasst aufeinanderfolgende PLZ zu Bereichen zusammen (Name = Ort der ersten PLZ, bei mehreren Orten mit "…").
     *
     * @param array<string, string> $plzNames PLZ => Ort
     *
     * @return list<array{from: string, to: string, name: string}>
     */
    private static function ranges(array $plzNames): array
    {
        $codes = array_map('strval', array_keys($plzNames));
        sort($codes, \SORT_STRING);
        $ranges = [];
        foreach ($codes as $plz) {
            $last = array_key_last($ranges);
            if (null !== $last && self::follows($ranges[$last]['to'], $plz)) {
                $ranges[$last]['to'] = $plz;
                if ($plzNames[$plz] !== $ranges[$last]['first']) {
                    $ranges[$last]['more'] = true;
                }
                continue;
            }
            $ranges[] = ['from' => $plz, 'to' => $plz, 'first' => $plzNames[$plz], 'more' => false];
        }

        return array_map(static fn (array $range): array => [
            'from' => $range['from'],
            'to' => $range['to'],
            'name' => $range['first'].($range['more'] ? ' …' : ''),
        ], $ranges);
    }

    private static function follows(string $previous, string $plz): bool
    {
        return ctype_digit($previous) && ctype_digit($plz) && \strlen($previous) === \strlen($plz) && (int) $plz === (int) $previous + 1;
    }
}

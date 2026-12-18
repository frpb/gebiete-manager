<?php

namespace App\Module\Zone\Export;

use Doctrine\DBAL\Connection;

/**
 * Gemeinsamer Aufbau der tflow-Gebietsdateien (Zustellung und Abholung):
 *
 *   ZON_BEREICH;ZON_STAID;ZON_PLZVON;ZON_PLZBIS;ZON_DATVON;ZON_DATBIS;ZON_ORTVON;ZON_ORTBIS;ZON_ZONE;ZON_SPERRE
 *   OSL-V-GEB;AT;1000;1099;;;;;256;0
 *
 * - ZON_ZONE ist die Partnernummer (rel_relid) des mit der Zone verknüpften Systempartners (zon_relid).
 * - Direkt aneinander anschließende PLZ-Bereiche (bis + 1 = von) mit demselben Partner werden zu
 *   einer Zeile zusammengefasst, z. B. 1240–1599 und 1600–1999 zu 1240–1999.
 * - Sortierung nach Land und PLZ; leeres "PLZ bis" wird mit "PLZ von" gefüllt.
 *
 * Welche Bereiche in die Datei kommen, bestimmt die jeweilige Klasse über getRanges().
 */
abstract class AbstractTflowGebieteExport implements ZoneExportInterface
{
    private const HEADER = ['ZON_BEREICH', 'ZON_STAID', 'ZON_PLZVON', 'ZON_PLZBIS', 'ZON_DATVON', 'ZON_DATBIS', 'ZON_ORTVON', 'ZON_ORTBIS', 'ZON_ZONE', 'ZON_SPERRE'];

    public function __construct(protected readonly Connection $connection)
    {
    }

    /** Wert der Spalte ZON_BEREICH, z. B. OSL-V-GEB. */
    abstract protected function getBereich(): string;

    /**
     * PLZ-Bereiche der Datei je Land, sortiert nach PLZ von.
     *
     * @return array<string, list<array{from: string, to: string, partner: string}>>
     */
    abstract protected function getRanges(?\DateTimeImmutable $validTo): array;

    public function getHeader(?\DateTimeImmutable $validTo): array
    {
        return self::HEADER;
    }

    public function getRows(?\DateTimeImmutable $validTo): iterable
    {
        foreach ($this->getRanges($validTo) as $country => $ranges) {
            $current = null;
            foreach ($ranges as $range) {
                if (null !== $current && $current['partner'] === $range['partner'] && self::follows($current['to'], $range['from'])) {
                    $current['to'] = $range['to'];
                    continue;
                }
                if (null !== $current) {
                    yield $this->line((string) $country, $current);
                }
                $current = $range;
            }
            if (null !== $current) {
                yield $this->line((string) $country, $current);
            }
        }
    }

    /**
     * Alle Bereiche eines Zonentyps in einer Version, je Land sortiert.
     *
     * @return array<string, list<array{from: string, to: string, partner: string}>>
     */
    protected function fetchRanges(string $zoneType, ?\DateTimeImmutable $validTo): array
    {
        // Gesicherte Version: Relid wie beim Anlegen der Version (srel_partner_version), sonst aktueller Stand.
        $sql = 'SELECT z.zon_cntcode AS country, z.zon_zip_from AS zip_from, z.zon_zip_to AS zip_to, COALESCE(pv.pve_relid, p.rel_relid) AS partner
                FROM szon_zone z
                LEFT JOIN srel_partner p ON p.rel_id = z.zon_relid
                LEFT JOIN srel_partner_version pv ON pv.pve_rel_id = z.zon_relid AND pv.pve_valid_to = z.zon_valid_to
                WHERE z.zon_ztyid = ? AND '.(null === $validTo ? 'z.zon_valid_to IS NULL' : 'z.zon_valid_to = ?').'
                ORDER BY z.zon_cntcode, z.zon_zip_from, z.zon_zip_to';
        $params = [$zoneType];
        if (null !== $validTo) {
            $params[] = $validTo->format('Y-m-d');
        }

        $ranges = [];
        foreach ($this->connection->iterateAssociative($sql, $params) as $zone) {
            $from = (string) $zone['zip_from'];
            $ranges[(string) $zone['country']][] = [
                'from' => $from,
                'to' => '' !== (string) ($zone['zip_to'] ?? '') ? (string) $zone['zip_to'] : $from,
                'partner' => (string) ($zone['partner'] ?? ''),
            ];
        }

        return $ranges;
    }

    /**
     * Schließt $from direkt an $to an? Nur bei rein numerischen PLZ gleicher Länge.
     */
    protected static function follows(string $to, string $from): bool
    {
        return ctype_digit($to) && ctype_digit($from) && strlen($to) === strlen($from) && (int) $from === (int) $to + 1;
    }

    /**
     * @param array{from: string, to: string, partner: string} $range
     *
     * @return list<string>
     */
    private function line(string $country, array $range): array
    {
        return [$this->getBereich(), $country, $range['from'], $range['to'], '', '', '', '', $range['partner'], '0'];
    }
}

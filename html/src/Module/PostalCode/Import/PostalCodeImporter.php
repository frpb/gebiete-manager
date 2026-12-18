<?php

namespace App\Module\PostalCode\Import;

use Doctrine\DBAL\Connection;

/**
 * Importiert die Datafactory-Datei der Deutschen Post (DFBASIC_<Jahr>_m<Monat>.txt) nach spst_postal_code.
 *
 * Dateiformat: CSV mit Semikolon, Kopfzeile, Windows-1252 (UTF-8 wird ebenfalls erkannt):
 *   PLZ;ALORT;ONAME;OZUSATZ;OTL_NAME;BUNDESLAND;REGIERUNGSBEZIRK;KREIS;GEMEINDE;PLZ_ART_AUSLIEFERUNG;PLZ_KGS
 *
 * - Die Datei wird zeilenweise gelesen und in Paketen (mehrzeilige INSERTs) geschrieben: der Speicherbedarf
 *   hängt nicht von der Dateigröße ab.
 * - Importiert wird je Land (Standard DE): der Bestand dieses Landes wird komplett ersetzt, andere Länder bleiben
 *   unberührt. Alles in einer Transaktion: bei einem Fehler bleibt der alte Stand erhalten.
 * - Fehlerhafte Zeilen (falsche Spaltenzahl, PLZ ungültig – für DE 5-stellig –, Ort leer) brechen den Import ab,
 *   mit Zeilennummer.
 */
final class PostalCodeImporter
{
    public const HEADER = ['PLZ', 'ALORT', 'ONAME', 'OZUSATZ', 'OTL_NAME', 'BUNDESLAND', 'REGIERUNGSBEZIRK', 'KREIS', 'GEMEINDE', 'PLZ_ART_AUSLIEFERUNG', 'PLZ_KGS'];

    private const COLUMNS = ['pst_cntcode', 'pst_plz', 'pst_alort', 'pst_oname', 'pst_ozusatz', 'pst_otl_name', 'pst_bundesland', 'pst_regierungsbezirk', 'pst_kreis', 'pst_gemeinde', 'pst_plz_art', 'pst_plz_kgs', 'pst_source'];

    /** Maximale Feldlängen der Tabelle (gleiche Reihenfolge wie HEADER). */
    private const MAX_LENGTH = [10, 8, 60, 60, 80, 40, 80, 80, 80, 40, 8];

    private const BATCH_SIZE = 1000;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param callable(int $rows): void|null $progress wird nach jedem Paket mit der Zahl der gelesenen Zeilen aufgerufen
     *
     * @param string $country Land der PLZ (ISO-Code aus der Länderliste), z. B. DE
     *
     * @return array{rows: int, postalCodes: int, deleted: int, source: string, country: string}
     *
     * @throws \RuntimeException bei unbekanntem Land, unlesbarer Datei, falscher Kopfzeile oder fehlerhafter Zeile
     */
    public function import(string $path, bool $dryRun = false, ?callable $progress = null, string $country = 'DE'): array
    {
        $country = strtoupper(trim($country));
        if (false === $this->connection->fetchOne('SELECT 1 FROM scnt_country WHERE cnt_code = ?', [$country])) {
            throw new \RuntimeException(sprintf('Das Land „%s“ gibt es in der Länderliste nicht. Bitte zuerst unter Länder anlegen.', $country));
        }

        $handle = @fopen($path, 'r');
        if (false === $handle) {
            throw new \RuntimeException(sprintf('Die Datei „%s“ kann nicht gelesen werden.', $path));
        }
        $source = mb_substr(pathinfo($path, \PATHINFO_FILENAME), 0, 40);

        try {
            $header = $this->readLine($handle);
            if (null === $header || self::HEADER !== array_map(static fn (string $v): string => trim($v, " \u{FEFF}"), $header)) {
                throw new \RuntimeException(sprintf('Unerwartete Kopfzeile. Erwartet: %s', implode(';', self::HEADER)));
            }

            $run = function (Connection $connection) use ($handle, $source, $dryRun, $progress, $country): array {
                $deleted = $dryRun ? 0 : (int) $connection->executeStatement('DELETE FROM spst_postal_code WHERE pst_cntcode = ?', [$country]);
                $rows = 0;
                $line = 1;
                $batch = [];
                $postalCodes = [];
                while (null !== ($fields = $this->readLine($handle))) {
                    ++$line;
                    if ([''] === $fields || [] === $fields) {
                        continue;
                    }
                    $values = $this->validate($fields, $line, $country);
                    $postalCodes[$values[0]] = true;
                    array_unshift($values, $country);
                    $values[] = $source;
                    $batch[] = $values;
                    ++$rows;
                    if (\count($batch) >= self::BATCH_SIZE) {
                        $dryRun || $this->insert($connection, $batch);
                        $batch = [];
                        $progress && $progress($rows);
                    }
                }
                if ([] !== $batch) {
                    $dryRun || $this->insert($connection, $batch);
                    $progress && $progress($rows);
                }
                if (0 === $rows) {
                    throw new \RuntimeException('Die Datei enthält keine Datenzeilen.');
                }

                return ['rows' => $rows, 'postalCodes' => \count($postalCodes), 'deleted' => $deleted, 'source' => $source, 'country' => $country];
            };

            return $dryRun ? $run($this->connection) : $this->connection->transactional($run);
        } finally {
            fclose($handle);
        }
    }

    /**
     * Eine CSV-Zeile lesen und nach UTF-8 umwandeln (Windows-1252, falls kein gültiges UTF-8).
     *
     * @param resource $handle
     *
     * @return list<string>|null null am Dateiende
     */
    private function readLine($handle): ?array
    {
        $raw = fgets($handle);
        if (false === $raw) {
            return null;
        }
        $raw = rtrim($raw, "\r\n");
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }

        return str_getcsv($raw, ';', '"', '');
    }

    /**
     * @param list<string> $fields
     *
     * @return list<string|null> Werte in Spaltenreihenfolge, leere Felder als null (Pflichtfelder als Text)
     */
    private function validate(array $fields, int $line, string $country): array
    {
        if (\count($fields) !== \count(self::HEADER)) {
            throw new \RuntimeException(sprintf('Zeile %d: %d statt %d Spalten.', $line, \count($fields), \count(self::HEADER)));
        }
        $values = [];
        foreach ($fields as $i => $value) {
            $value = trim($value);
            if (mb_strlen($value) > self::MAX_LENGTH[$i]) {
                throw new \RuntimeException(sprintf('Zeile %d: %s ist länger als %d Zeichen („%s“).', $line, self::HEADER[$i], self::MAX_LENGTH[$i], $value));
            }
            $values[] = $value;
        }
        if ('DE' === $country ? !preg_match('/^\d{5}$/', $values[0]) : !preg_match('/^[A-Z0-9][A-Z0-9 -]{0,9}$/i', $values[0])) {
            throw new \RuntimeException(sprintf('DE' === $country ? 'Zeile %d: PLZ „%s“ ist nicht 5-stellig.' : 'Zeile %d: PLZ „%s“ ist ungültig.', $line, $values[0]));
        }
        if ('' === $values[2]) {
            throw new \RuntimeException(sprintf('Zeile %d: Ort (ONAME) ist leer.', $line));
        }

        // Pflichtfelder: PLZ, ALORT, ONAME, PLZ_ART_AUSLIEFERUNG; sonst leer => NULL.
        foreach ($values as $i => $value) {
            if ('' === $value && !\in_array($i, [0, 1, 2, 9], true)) {
                $values[$i] = null;
            }
        }

        return $values;
    }

    /**
     * @param list<list<string|null>> $batch
     */
    private function insert(Connection $connection, array $batch): void
    {
        $placeholders = '('.implode(', ', array_fill(0, \count(self::COLUMNS), '?')).')';
        $connection->executeStatement(
            'INSERT INTO spst_postal_code ('.implode(', ', self::COLUMNS).') VALUES '.implode(', ', array_fill(0, \count($batch), $placeholders)),
            array_merge(...$batch),
        );
    }
}

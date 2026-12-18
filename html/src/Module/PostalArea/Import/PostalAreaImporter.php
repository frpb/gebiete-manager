<?php

namespace App\Module\PostalArea\Import;

use Doctrine\DBAL\Connection;

/**
 * Import der PLZ-Flächen aus einer GeoJSON-Datei (FeatureCollection, auch als .gz oder in einer .zip),
 * z. B. OpenStreetMap-Daten (github.com/yetzt/postleitzahlen) oder Daten der Deutschen Post als GeoJSON.
 *
 * - Die Datei wird gestreamt gelesen (auch mehrere 100 MB), Feature für Feature.
 * - Die PLZ steht in einer der Eigenschaften postcode, plz, plz_code, postleitzahl, PLZ, PLZ5, zip;
 *   rein numerische PLZ kürzer als die Länge des Landes werden links mit 0 aufgefüllt (DE: 5 Stellen).
 * - Mehrere Flächen derselben PLZ werden zu einem MultiPolygon zusammengefasst.
 * - Die Flächen werden für die Karte vereinfacht (Douglas-Peucker, Toleranz in Grad) und auf 5 Nachkommastellen
 *   gerundet; der Mittelpunkt ist der Schwerpunkt der größten Teilfläche (aus der Originalfläche).
 *
 * Die Flächen des Landes werden in einer Transaktion komplett ersetzt; bei einem Fehler bleibt der alte Stand.
 */
final class PostalAreaImporter
{
    /** Toleranz der Vereinfachung in Grad (0,0012° ≈ 85–130 m). */
    public const DEFAULT_TOLERANCE = 0.0012;

    private const POSTCODE_PROPERTIES = ['postcode', 'plz', 'plz_code', 'postleitzahl', 'PLZ', 'PLZ5', 'Plz', 'zip', 'postal_code'];
    private const POSTCODE_LENGTH = ['DE' => 5, 'AT' => 4, 'CH' => 4];
    private const BATCH = 200;

    public function __construct(private readonly Connection $connection)
    {
    }

    /**
     * @param callable(int): void|null $progress Anzahl gelesener Features
     *
     * @return array{features: int, postalCodes: int, skipped: int, points: int, deleted: int, source: string, country: string}
     */
    public function import(string $path, string $country = 'DE', float $tolerance = self::DEFAULT_TOLERANCE, bool $dryRun = false, ?callable $progress = null, ?string $source = null): array
    {
        $country = strtoupper($country);
        if (1 !== preg_match('/^[A-Z]{2}$/', $country)) {
            throw new \RuntimeException(sprintf('Ungültiges Land „%s“.', $country));
        }
        $source ??= mb_substr(pathinfo($path, \PATHINFO_FILENAME), 0, 100);

        /** @var array<string, array{polygons: list<string>, points: int, centroid: array{0: float, 1: float}, area: float}> $areas */
        $areas = [];
        $features = 0;
        $skipped = 0;
        foreach ($this->readFeatures($path) as $json) {
            ++$features;
            if (null !== $progress && 0 === $features % 100) {
                $progress($features);
            }
            $feature = json_decode($json, true);
            if (!\is_array($feature)) {
                throw new \RuntimeException(sprintf('Feature %d ist kein gültiges JSON.', $features));
            }
            $postalCode = $this->postalCode($feature['properties'] ?? [], $country);
            $polygons = self::polygons($feature['geometry'] ?? null);
            if (null === $postalCode || [] === $polygons) {
                ++$skipped;
                continue;
            }
            foreach ($polygons as $polygon) {
                [$centroid, $area] = self::centroid($polygon[0]);
                $simplified = self::simplifyPolygon($polygon, $tolerance);
                $entry = &$areas[$postalCode];
                $entry ??= ['polygons' => [], 'points' => 0, 'centroid' => $centroid, 'area' => 0.0];
                if (null !== $simplified) {
                    // Als JSON-Text ablegen, das spart bei 8.000 PLZ viel Speicher.
                    $entry['polygons'][] = json_encode($simplified, \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
                    $entry['points'] += array_sum(array_map('count', $simplified));
                }
                if ($area > $entry['area']) {
                    $entry['area'] = $area;
                    $entry['centroid'] = $centroid;
                }
                unset($entry);
            }
        }
        $progress && $progress($features);
        if ([] === $areas) {
            throw new \RuntimeException(sprintf('Keine PLZ-Flächen gefunden (%d Features gelesen). Erwartet wird eine GeoJSON-FeatureCollection mit der PLZ in „postcode“ oder „plz“.', $features));
        }
        ksort($areas, \SORT_STRING);

        $points = 0;
        $rows = [];
        foreach ($areas as $postalCode => $entry) {
            if ([] === $entry['polygons']) {
                ++$skipped; // auch fein vereinfacht nichts übrig (winzige Fläche)
                continue;
            }
            $points += $entry['points'];
            $geometry = 1 === \count($entry['polygons'])
                ? '{"type":"Polygon","coordinates":'.$entry['polygons'][0].'}'
                : '{"type":"MultiPolygon","coordinates":['.implode(',', $entry['polygons']).']}';
            $rows[] = [(string) $postalCode, round($entry['centroid'][1], 6), round($entry['centroid'][0], 6), $geometry];
        }

        $deleted = 0;
        if (!$dryRun) {
            $this->connection->transactional(function (Connection $connection) use ($rows, $country, $source, &$deleted): void {
                $deleted = (int) $connection->executeStatement('DELETE FROM sgeo_postal_area WHERE gpa_cntcode = ?', [$country]);
                $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
                foreach (array_chunk($rows, self::BATCH) as $chunk) {
                    $values = [];
                    $params = [];
                    foreach ($chunk as [$postalCode, $lat, $lng, $geometry]) {
                        $values[] = '(?, ?, ?, ?, ?, ?, ?)';
                        array_push($params, $country, $postalCode, $lat, $lng, $geometry, $source, $now);
                    }
                    $connection->executeStatement(
                        'INSERT INTO sgeo_postal_area (gpa_cntcode, gpa_plz, gpa_lat, gpa_lng, gpa_geometry, gpa_source, gpa_imported_at) VALUES '.implode(', ', $values),
                        $params,
                    );
                }
            });
        }

        return ['features' => $features, 'postalCodes' => \count($rows), 'skipped' => $skipped, 'points' => $points, 'deleted' => $deleted, 'source' => $source, 'country' => $country];
    }

    /**
     * Liefert die Features einer GeoJSON-FeatureCollection einzeln als JSON-Text, ohne die ganze Datei zu laden.
     *
     * @return \Generator<int, string>
     */
    private function readFeatures(string $path): \Generator
    {
        $handle = $this->open($path);
        try {
            $buffer = '';
            $offset = 0;
            $eof = false;
            $read = static function () use ($handle, &$buffer, &$offset, &$eof): bool {
                if ($eof) {
                    return false;
                }
                $chunk = fread($handle, 1 << 20);
                if (false === $chunk || '' === $chunk) {
                    $eof = feof($handle) || false === $chunk;
                    if ('' === $chunk && !feof($handle)) {
                        return true;
                    }

                    return false;
                }
                $buffer = substr($buffer, $offset).$chunk;
                $offset = 0;

                return true;
            };

            // Bis zum Array "features": [ vorspulen.
            while (1 !== preg_match('/"features"\s*:\s*\[/', $buffer, $match, \PREG_OFFSET_CAPTURE)) {
                if (\strlen($buffer) > (4 << 20)) {
                    $buffer = substr($buffer, -1024);
                }
                if (!$read()) {
                    throw new \RuntimeException('Keine GeoJSON-FeatureCollection: „features“ nicht gefunden.');
                }
            }
            $offset = $match[0][1] + \strlen($match[0][0]);

            // Objekte der Tiefe 1 im Array einzeln herausschneiden (Klammern in Texten werden übersprungen).
            $start = null;
            $depth = 0;
            $position = $offset;
            while (true) {
                $length = \strlen($buffer);
                while ($position < $length) {
                    $position += strcspn($buffer, '{}"]', $position);
                    if ($position >= $length) {
                        break;
                    }
                    $char = $buffer[$position];
                    if ('"' === $char) {
                        // Ende des Textes suchen (Escapes beachten); fehlt es im Puffer, nachladen.
                        $end = $position + 1;
                        while (true) {
                            $end += strcspn($buffer, '"\\', $end);
                            if ($end >= $length) {
                                break;
                            }
                            if ('\\' === $buffer[$end]) {
                                $end += 2;
                                continue;
                            }
                            break;
                        }
                        if ($end >= $length) {
                            break; // Text reicht über den Puffer hinaus
                        }
                        $position = $end + 1;
                        continue;
                    }
                    if ('{' === $char) {
                        if (0 === $depth) {
                            $start = $position;
                        }
                        ++$depth;
                    } elseif ('}' === $char) {
                        --$depth;
                        if (0 === $depth && null !== $start) {
                            yield substr($buffer, $start, $position - $start + 1);
                            $start = null;
                        }
                    } elseif (']' === $char && 0 === $depth) {
                        return; // Ende des features-Arrays
                    }
                    ++$position;
                }

                // Puffer nachladen; ein angefangenes Feature bzw. ein angefangener Text bleibt erhalten.
                $keep = $start ?? $position;
                $keep = min($keep, $position);
                $offset = $keep;
                $position -= $keep;
                if (null !== $start) {
                    $start -= $keep;
                }
                if (!$read()) {
                    throw new \RuntimeException('Die Datei endet mitten in der FeatureCollection.');
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * @return resource
     */
    private function open(string $path)
    {
        if (!is_file($path)) {
            throw new \RuntimeException(sprintf('Datei nicht gefunden: %s', $path));
        }
        $extension = strtolower(pathinfo($path, \PATHINFO_EXTENSION));
        $target = $path;
        if ('gz' === $extension) {
            $target = 'compress.zlib://'.$path;
        } elseif ('zip' === $extension) {
            $zip = new \ZipArchive();
            if (true !== $zip->open($path)) {
                throw new \RuntimeException('Die ZIP-Datei lässt sich nicht öffnen.');
            }
            $inner = null;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                $name = (string) $zip->getNameIndex($i);
                if (preg_match('/\.(geo)?json$/i', $name)) {
                    $inner = $name;
                    break;
                }
            }
            $zip->close();
            if (null === $inner) {
                throw new \RuntimeException('In der ZIP-Datei ist keine .geojson- oder .json-Datei.');
            }
            $target = 'zip://'.$path.'#'.$inner;
        }
        $handle = @fopen($target, 'rb');
        if (false === $handle) {
            throw new \RuntimeException('Die Datei lässt sich nicht lesen.');
        }

        return $handle;
    }

    /** PLZ aus den Eigenschaften, ggf. links mit 0 aufgefüllt; null, wenn keine passende PLZ dabei ist. */
    private function postalCode(mixed $properties, string $country): ?string
    {
        if (!\is_array($properties)) {
            return null;
        }
        foreach (self::POSTCODE_PROPERTIES as $key) {
            if (!isset($properties[$key]) || !\is_scalar($properties[$key])) {
                continue;
            }
            $value = strtoupper(trim((string) $properties[$key]));
            if ('' === $value) {
                continue;
            }
            $length = self::POSTCODE_LENGTH[$country] ?? null;
            if (null !== $length && ctype_digit($value) && \strlen($value) < $length) {
                $value = str_pad($value, $length, '0', \STR_PAD_LEFT);
            }
            if (null !== $length && (!ctype_digit($value) || \strlen($value) !== $length)) {
                return null;
            }

            return 1 === preg_match('/^[A-Z0-9 -]{2,10}$/', $value) ? $value : null;
        }

        return null;
    }

    /**
     * Polygone einer Geometrie (Polygon/MultiPolygon/GeometryCollection), je Polygon die Ringe als Punktlisten.
     *
     * @return list<list<list<array{0: float, 1: float}>>>
     */
    private static function polygons(mixed $geometry): array
    {
        if (!\is_array($geometry)) {
            return [];
        }

        return match ($geometry['type'] ?? null) {
            'Polygon' => self::validPolygons([$geometry['coordinates'] ?? []]),
            'MultiPolygon' => self::validPolygons($geometry['coordinates'] ?? []),
            'GeometryCollection' => array_merge([], ...array_map(self::polygons(...), $geometry['geometries'] ?? [])),
            default => [],
        };
    }

    /**
     * @return list<list<list<array{0: float, 1: float}>>>
     */
    private static function validPolygons(mixed $polygons): array
    {
        $result = [];
        foreach (\is_array($polygons) ? $polygons : [] as $polygon) {
            $rings = [];
            foreach (\is_array($polygon) ? $polygon : [] as $ring) {
                $points = [];
                foreach (\is_array($ring) ? $ring : [] as $point) {
                    if (\is_array($point) && isset($point[0], $point[1]) && is_numeric($point[0]) && is_numeric($point[1])) {
                        $points[] = [(float) $point[0], (float) $point[1]];
                    }
                }
                if (\count($points) >= 4) {
                    $rings[] = $points;
                }
            }
            if ([] !== $rings) {
                $result[] = $rings;
            }
        }

        return $result;
    }

    /**
     * Vereinfachte Ringe eines Polygons; Löcher, die zu klein werden, entfallen. null, wenn die Außenfläche wegfällt.
     *
     * @param list<list<array{0: float, 1: float}>> $polygon
     *
     * @return list<list<array{0: float, 1: float}>>|null
     */
    private static function simplifyPolygon(array $polygon, float $tolerance): ?array
    {
        $result = [];
        foreach ($polygon as $index => $ring) {
            $simplified = self::simplifyRing($ring, $tolerance);
            if (null === $simplified && 0 === $index) {
                // Kleine Außenfläche (z. B. Großkunden-PLZ) nicht verlieren: feiner vereinfachen.
                $simplified = self::simplifyRing($ring, $tolerance / 20);
                if (null === $simplified) {
                    return null;
                }
            }
            if (null === $simplified) {
                continue;
            }
            $result[] = $simplified;
        }

        return $result;
    }

    /**
     * Douglas-Peucker für einen geschlossenen Ring; Ergebnis gerundet und wieder geschlossen.
     * Winzige Ringe (Ausdehnung unter der Toleranz) ergeben null.
     *
     * @param list<array{0: float, 1: float}> $ring
     *
     * @return list<array{0: float, 1: float}>|null
     */
    private static function simplifyRing(array $ring, float $tolerance): ?array
    {
        $xs = array_column($ring, 0);
        $ys = array_column($ring, 1);
        if (max($xs) - min($xs) < $tolerance && max($ys) - min($ys) < $tolerance) {
            return null;
        }
        if ($ring[0] !== $ring[\count($ring) - 1]) {
            $ring[] = $ring[0];
        }

        // Ring an dem vom Start am weitesten entfernten Punkt teilen, beide Hälften vereinfachen.
        $last = \count($ring) - 1;
        $far = 0;
        $farDistance = -1.0;
        for ($i = 1; $i < $last; ++$i) {
            $distance = ($ring[$i][0] - $ring[0][0]) ** 2 + ($ring[$i][1] - $ring[0][1]) ** 2;
            if ($distance > $farDistance) {
                [$far, $farDistance] = [$i, $distance];
            }
        }
        $keep = array_fill(0, $last + 1, false);
        $keep[0] = $keep[$far] = $keep[$last] = true;
        self::douglasPeucker($ring, 0, $far, $tolerance * $tolerance, $keep);
        self::douglasPeucker($ring, $far, $last, $tolerance * $tolerance, $keep);

        $result = [];
        foreach ($ring as $i => $point) {
            if ($keep[$i]) {
                $rounded = [round($point[0], 5), round($point[1], 5)];
                if ([] === $result || $result[\count($result) - 1] !== $rounded) {
                    $result[] = $rounded;
                }
            }
        }
        if (\count($result) < 4) {
            return null;
        }

        return $result;
    }

    /**
     * @param list<array{0: float, 1: float}> $points
     * @param array<int, bool>                $keep
     */
    private static function douglasPeucker(array $points, int $first, int $last, float $toleranceSquared, array &$keep): void
    {
        $stack = [[$first, $last]];
        while ([] !== $stack) {
            [$a, $b] = array_pop($stack);
            if ($b - $a < 2) {
                continue;
            }
            [$ax, $ay] = $points[$a];
            [$bx, $by] = $points[$b];
            $dx = $bx - $ax;
            $dy = $by - $ay;
            $lengthSquared = $dx * $dx + $dy * $dy;
            $max = -1.0;
            $index = $a;
            for ($i = $a + 1; $i < $b; ++$i) {
                [$px, $py] = $points[$i];
                if (0.0 === $lengthSquared) {
                    $distance = ($px - $ax) ** 2 + ($py - $ay) ** 2;
                } else {
                    $t = max(0.0, min(1.0, (($px - $ax) * $dx + ($py - $ay) * $dy) / $lengthSquared));
                    $distance = ($px - $ax - $t * $dx) ** 2 + ($py - $ay - $t * $dy) ** 2;
                }
                if ($distance > $max) {
                    [$max, $index] = [$distance, $i];
                }
            }
            if ($max > $toleranceSquared) {
                $keep[$index] = true;
                $stack[] = [$a, $index];
                $stack[] = [$index, $b];
            }
        }
    }

    /**
     * Schwerpunkt und Fläche (in Grad², nur zum Vergleich) eines Außenrings.
     *
     * @param list<array{0: float, 1: float}> $ring
     *
     * @return array{0: array{0: float, 1: float}, 1: float}
     */
    private static function centroid(array $ring): array
    {
        $area = 0.0;
        $cx = 0.0;
        $cy = 0.0;
        $count = \count($ring);
        for ($i = 0, $j = $count - 1; $i < $count; $j = $i++) {
            $cross = $ring[$j][0] * $ring[$i][1] - $ring[$i][0] * $ring[$j][1];
            $area += $cross;
            $cx += ($ring[$j][0] + $ring[$i][0]) * $cross;
            $cy += ($ring[$j][1] + $ring[$i][1]) * $cross;
        }
        if (abs($area) < 1e-12) {
            $xs = array_column($ring, 0);
            $ys = array_column($ring, 1);

            return [[array_sum($xs) / $count, array_sum($ys) / $count], 0.0];
        }

        return [[$cx / (3 * $area), $cy / (3 * $area)], abs($area / 2)];
    }
}

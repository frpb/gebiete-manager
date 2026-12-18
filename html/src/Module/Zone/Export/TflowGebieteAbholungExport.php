<?php

namespace App\Module\Zone\Export;

/**
 * Download "tflowgebiete__abh": Verteilergebiete Abholung, z. B. 20270101_tflowgebiete__abh.csv.
 *
 * Grundlage sind die Verteilergebiete Zustellung (OSL-V-GEB). Einträge aus OSL-AB-GEB übersteuern sie:
 * Wo ein Abhol-Bereich liegt, gilt dessen Partner; der Zustell-Bereich wird dort ausgeschnitten.
 *
 *   OSL-V-GEB  DE 01000–01999 Partner 237
 *   OSL-AB-GEB DE 01100–01199 Partner 107
 *   ergibt     DE 01000–01099 237 | 01100–01199 107 | 01200–01999 237
 *
 * Aufbau der Datei wie tflowgebiete (siehe AbstractTflowGebieteExport), ZON_BEREICH = OSL-AB-GEB.
 */
final class TflowGebieteAbholungExport extends AbstractTflowGebieteExport
{
    public const ZONE_TYPE = 'OSL-AB-GEB';

    public static function getKey(): string
    {
        return 'abh';
    }

    /** Reihenfolge der Dashboard-Spalten: höhere Zahl weiter links. */
    public static function getPriority(): int
    {
        return 20;
    }

    public function getLabel(): string
    {
        return 'tflowgebiete__abh';
    }

    public function getFilename(?\DateTimeImmutable $validTo, string $extension): string
    {
        // Aktueller Bestand: heutiges Datum im Dateinamen.
        return ($validTo ?? new \DateTimeImmutable('today'))->format('Ymd').'_tflowgebiete__abh.'.$extension;
    }

    protected function getBereich(): string
    {
        return self::ZONE_TYPE;
    }

    protected function getRanges(?\DateTimeImmutable $validTo): array
    {
        $base = $this->fetchRanges(TflowGebieteExport::ZONE_TYPE, $validTo);
        $overrides = $this->fetchRanges(self::ZONE_TYPE, $validTo);

        $result = [];
        foreach (array_unique([...array_keys($base), ...array_keys($overrides)]) as $country) {
            $country = (string) $country;
            $countryOverrides = $overrides[$country] ?? [];
            $ranges = $countryOverrides;
            foreach ($base[$country] ?? [] as $range) {
                foreach (self::subtract($range, $countryOverrides) as $rest) {
                    $ranges[] = $rest;
                }
            }
            usort($ranges, static fn (array $a, array $b): int => [$a['from'], $a['to']] <=> [$b['from'], $b['to']]);
            $result[$country] = $ranges;
        }
        ksort($result, SORT_STRING);

        return $result;
    }

    /**
     * Schneidet alle Übersteuerungen aus einem Zustell-Bereich aus; übrig bleiben die Teilstücke.
     * Bei nicht rein numerischen PLZ kann nicht gerechnet werden: Ein überlappter Bereich entfällt dann ganz.
     *
     * @param array{from: string, to: string, partner: string}       $range
     * @param list<array{from: string, to: string, partner: string}> $overrides
     *
     * @return list<array{from: string, to: string, partner: string}>
     */
    private static function subtract(array $range, array $overrides): array
    {
        $pieces = [$range];
        foreach ($overrides as $override) {
            $next = [];
            foreach ($pieces as $piece) {
                // Keine Überschneidung (Vergleich als Text, PLZ eines Landes haben gleiche Länge).
                if (strcmp($override['to'], $piece['from']) < 0 || strcmp($override['from'], $piece['to']) > 0) {
                    $next[] = $piece;
                    continue;
                }
                if (!self::numeric($piece, $override)) {
                    continue;
                }
                $length = strlen($piece['from']);
                if (strcmp($override['from'], $piece['from']) > 0) {
                    $next[] = ['from' => $piece['from'], 'to' => str_pad((string) ((int) $override['from'] - 1), $length, '0', STR_PAD_LEFT), 'partner' => $piece['partner']];
                }
                if (strcmp($override['to'], $piece['to']) < 0) {
                    $next[] = ['from' => str_pad((string) ((int) $override['to'] + 1), $length, '0', STR_PAD_LEFT), 'to' => $piece['to'], 'partner' => $piece['partner']];
                }
            }
            $pieces = $next;
        }

        return $pieces;
    }

    /**
     * @param array{from: string, to: string, partner: string} $piece
     * @param array{from: string, to: string, partner: string} $override
     */
    private static function numeric(array $piece, array $override): bool
    {
        $length = strlen($piece['from']);
        foreach ([$piece['from'], $piece['to'], $override['from'], $override['to']] as $zip) {
            if (!ctype_digit($zip) || strlen($zip) !== $length) {
                return false;
            }
        }

        return true;
    }
}

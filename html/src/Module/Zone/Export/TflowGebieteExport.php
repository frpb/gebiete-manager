<?php

namespace App\Module\Zone\Export;

/**
 * Download "tflowgebiete": alle Verteilergebiete Zustellung (Zonentyp OSL-V-GEB) einer Version,
 * alle Länder. Dateiname z. B. 20270101_tflowgebiete.csv. Aufbau siehe AbstractTflowGebieteExport.
 */
final class TflowGebieteExport extends AbstractTflowGebieteExport
{
    public const ZONE_TYPE = 'OSL-V-GEB';

    public static function getKey(): string
    {
        return 'vtl';
    }

    /** Reihenfolge der Dashboard-Spalten: höhere Zahl weiter links. */
    public static function getPriority(): int
    {
        return 30;
    }

    public function getLabel(): string
    {
        return 'tflowgebiete';
    }

    public function getFilename(?\DateTimeImmutable $validTo, string $extension): string
    {
        // Aktueller Bestand: heutiges Datum im Dateinamen.
        return ($validTo ?? new \DateTimeImmutable('today'))->format('Ymd').'_tflowgebiete.'.$extension;
    }

    protected function getBereich(): string
    {
        return self::ZONE_TYPE;
    }

    protected function getRanges(?\DateTimeImmutable $validTo): array
    {
        return $this->fetchRanges(self::ZONE_TYPE, $validTo);
    }
}

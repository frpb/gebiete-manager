<?php

namespace App\Module\Zone\Export;

use Symfony\Component\DependencyInjection\Attribute\AutoconfigureTag;

/**
 * Ein Download einer Zonen-Version (je Download eine eigene Service-Klasse).
 * Jede Klasse liefert Kopfzeile, Zeilen und Dateinamen; CSV und xlsx erzeugt AbstractZoneExport.
 */
#[AutoconfigureTag(self::TAG)]
interface ZoneExportInterface
{
    public const TAG = 'app.zone_export';

    /** Kurzname in der Download-Adresse, z. B. "vtl". */
    public static function getKey(): string;

    /** Reihenfolge der Dashboard-Spalten: höhere Zahl weiter links. */
    public static function getPriority(): int;

    /** Spaltenüberschrift im Dashboard. */
    public function getLabel(): string;

    /**
     * @param \DateTimeImmutable|null $validTo null = aktueller Bestand
     */
    public function getFilename(?\DateTimeImmutable $validTo, string $extension): string;

    /**
     * @param \DateTimeImmutable|null $validTo null = aktueller Bestand
     *
     * @return list<string>
     */
    public function getHeader(?\DateTimeImmutable $validTo): array;

    /**
     * @param \DateTimeImmutable|null $validTo null = aktueller Bestand
     *
     * @return iterable<list<string>>
     */
    public function getRows(?\DateTimeImmutable $validTo): iterable;
}

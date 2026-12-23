<?php

namespace App\Module\Zone\Export;

/**
 * Zusätzliche Angaben für die xlsx-Ausgabe: Blattname, Zahlenspalten und gelb hinterlegte Änderungen.
 * CSV bleibt davon unberührt (kennt keine Formatierung).
 */
interface StyledZoneExportInterface extends ZoneExportInterface
{
    public function getSheetTitle(): string;

    /** @return list<int> Spalten (ab 0), deren Werte als Zahl statt als Text geschrieben werden */
    public function getNumericColumns(): array;

    /**
     * Gegenüber der vorherigen Version geänderte Zellen.
     *
     * @param \DateTimeImmutable|null $validTo null = aktueller Bestand
     *
     * @return array<int|string, list<int>> Wert der ersten Spalte (z. B. PLZ) => geänderte Spalten (ab 0)
     */
    public function getChangedCells(?\DateTimeImmutable $validTo): array;
}

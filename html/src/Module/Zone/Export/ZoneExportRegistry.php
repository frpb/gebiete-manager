<?php

namespace App\Module\Zone\Export;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Alle Zonen-Downloads (jede Klasse mit ZoneExportInterface), in der Reihenfolge der Dashboard-Spalten.
 */
final class ZoneExportRegistry
{
    /** @var array<string, ZoneExportInterface> */
    private array $exports = [];

    /**
     * @param iterable<string, ZoneExportInterface> $exports
     */
    public function __construct(#[AutowireIterator(ZoneExportInterface::TAG, defaultIndexMethod: 'getKey', defaultPriorityMethod: 'getPriority')] iterable $exports)
    {
        foreach ($exports as $key => $export) {
            $this->exports[$key] = $export;
        }
    }

    /**
     * @return array<string, ZoneExportInterface>
     */
    public function all(): array
    {
        return $this->exports;
    }

    public function get(string $key): ?ZoneExportInterface
    {
        return $this->exports[$key] ?? null;
    }
}

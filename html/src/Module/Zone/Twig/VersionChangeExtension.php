<?php

namespace App\Module\Zone\Twig;

use App\Module\Zone\Service\VersionChangeTracker;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * version_changes('zones'|'surcharges'|'internationalZones'|'partners'|'postalZones'): Änderungen seit der zuletzt
 * angelegten Version für die Kennzeichnung in den Listen (siehe VersionChangeTracker); null = keine Version vorhanden.
 */
final class VersionChangeExtension extends AbstractExtension
{
    public function __construct(private readonly VersionChangeTracker $tracker)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('version_changes', $this->tracker->changes(...)),
        ];
    }
}

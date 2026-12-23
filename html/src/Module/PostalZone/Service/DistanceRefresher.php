<?php

namespace App\Module\PostalZone\Service;

use App\Module\Authentication\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Hält die Entfernungen des aktuellen Stands nach einer Änderung aktuell: neue Partneradresse, geändertes
 * Verteilergebiet Zustellung (PLZ-Bereiche oder PLZ-Zuordnung), wiederhergestellte Version.
 *
 *  1. nicht mehr benötigte Strecken löschen,
 *  2. bekannte Strecken in die PLZ-Zuordnung übernehmen,
 *  3. fehlende Strecken im Hintergrund abfragen (DistanceJob). Läuft schon eine Abfrage, nimmt sie die neuen mit.
 *
 * Ändert sich an den Strecken nichts (z. B. nur Straße oder Telefon), passiert auch nichts. Ein Fehler hier darf das
 * Speichern der eigentlichen Änderung nie verhindern.
 */
final class DistanceRefresher
{
    public function __construct(
        private readonly PostalZoneDistance $distance,
        private readonly DistanceJob $job,
        private readonly Security $security,
        private readonly LoggerInterface $logger,
    ) {
    }

    /** @return string|null Hinweis für den Benutzer; null = nichts zu tun */
    public function afterChange(): ?string
    {
        try {
            $deleted = $this->distance->removeUnused();
            $this->distance->applyCached();
            $missing = $this->distance->status()['missing'];

            $count = static fn (int $n, string $one, string $many): string => number_format($n, 0, ',', '.').' '.(1 === $n ? $one : $many);
            $parts = [];
            if ($deleted > 0) {
                $parts[] = $count($deleted, 'nicht mehr benötigte Entfernung', 'nicht mehr benötigte Entfernungen').' gelöscht.';
            }
            if ($missing > 0) {
                if (!$this->distance->isConfigured()) {
                    $parts[] = $count($missing, 'Entfernung fehlt', 'Entfernungen fehlen').'; für den Entfernungsdienst ist kein Token hinterlegt.';
                } else {
                    if (!$this->job->isActive()) {
                        $user = $this->security->getUser();
                        $this->job->start(false, $user instanceof User ? (int) $user->getId() : 0, (string) $user?->getUserIdentifier(), true);
                    }
                    $parts[] = $count($missing, 'Entfernung wird', 'Entfernungen werden').' im Hintergrund neu ermittelt.';
                }
            }

            return [] === $parts ? null : implode(' ', $parts);
        } catch (\Throwable $exception) {
            $this->logger->error('Entfernungen konnten nach einer Änderung nicht aktualisiert werden.', ['exception' => $exception]);

            return 'Die Entfernungen konnten nicht automatisch aktualisiert werden. Bitte in der PLZ-Zuordnung „Entfernungen abfragen“ starten.';
        }
    }

    /** Fehlende Entfernungen des aktuellen Stands, z. B. als Hinweis vor dem Einfrieren in einer Version. */
    public function missing(): int
    {
        try {
            return $this->distance->status()['missing'];
        } catch (\Throwable $exception) {
            $this->logger->error('Stand der Entfernungen nicht lesbar.', ['exception' => $exception]);

            return 0;
        }
    }
}

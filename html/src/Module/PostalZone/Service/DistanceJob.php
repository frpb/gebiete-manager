<?php

namespace App\Module\PostalZone\Service;

use App\Module\PostalZone\Message\FetchDistancesMessage;
use App\Module\Setting\Service\AppSettings;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Hintergrundabfrage der Entfernungen (Messenger, Worker-Container "osl-worker"). Es gibt immer höchstens einen Job;
 * sein Stand liegt als JSON in sapp_setting (Schlüssel distance_job):
 *
 *   id, state (queued | running | cancelling | done | cancelled | failed), refresh (alle neu abfragen),
 *   refreshBefore, userId, userName, queuedAt, startedAt, finishedAt, total, fetched, failed, remaining, error,
 *   examples, notified (Starter wurde über das Ende informiert), automatic (nach einer Änderung von selbst gestartet),
 *   followUpMissing (offene Strecken beim letzten Nachfassen, siehe runChunk)
 *
 * Der Handler arbeitet in Durchgängen von höchstens CHUNK_SECONDS und schickt sich danach selbst erneut in die
 * Warteschlange, bis nichts mehr offen ist – so bleiben Abbruch und Fortschritt möglich und ein Neustart des Workers
 * setzt einfach fort.
 */
final class DistanceJob
{
    public const SETTING = 'distance_job';
    public const CHUNK_SECONDS = 60.0;
    public const ACTIVE = ['queued', 'running', 'cancelling'];

    public function __construct(
        private readonly AppSettings $settings,
        private readonly PostalZoneDistance $distance,
        private readonly MessageBusInterface $bus,
    ) {
    }

    /** @return array<string, mixed>|null */
    public function get(): ?array
    {
        $json = $this->settings->get(self::SETTING);
        $job = null !== $json ? json_decode($json, true) : null;

        return \is_array($job) ? $job : null;
    }

    public function isActive(): bool
    {
        return \in_array($this->get()['state'] ?? null, self::ACTIVE, true);
    }

    /**
     * Neuen Job anlegen und in die Warteschlange stellen.
     *
     * @throws \DomainException wenn schon einer läuft oder kein Token hinterlegt ist
     */
    public function start(bool $refresh, int $userId, string $userName, bool $automatic = false): array
    {
        if ($this->isActive()) {
            throw new \DomainException('Es läuft bereits eine Abfrage der Entfernungen.');
        }
        if (!$this->distance->isConfigured()) {
            throw new \DomainException('Für die Distance-API des OSL-Clearings ist kein Token hinterlegt (Dashboard → Schnittstellen) – oder dort den Geo-Service wählen.');
        }
        $now = new \DateTimeImmutable();
        $status = $this->distance->status();
        $job = [
            'id' => bin2hex(random_bytes(8)),
            'state' => 'queued',
            'refresh' => $refresh,
            'refreshBefore' => $refresh ? $now->format('Y-m-d H:i:s') : null,
            'userId' => $userId,
            'userName' => $userName,
            'queuedAt' => $now->format(\DATE_ATOM),
            'startedAt' => null,
            'finishedAt' => null,
            'total' => $refresh ? $status['routes'] : $status['missing'],
            'fetched' => 0,
            'failed' => 0,
            'remaining' => $refresh ? $status['routes'] : $status['missing'],
            'error' => null,
            'examples' => [],
            'notified' => false,
            'automatic' => $automatic,
        ];
        $this->save($job);
        $this->bus->dispatch(new FetchDistancesMessage($job['id']));

        return $job;
    }

    /** Abbruch anfordern: der Worker hört nach der laufenden Abfrage auf; ein wartender Job endet sofort. */
    public function cancel(): void
    {
        $job = $this->get();
        if (null === $job || !\in_array($job['state'], self::ACTIVE, true)) {
            return;
        }
        if ('queued' === $job['state']) {
            $this->finish($job, 'cancelled');

            return;
        }
        $job['state'] = 'cancelling';
        $this->save($job);
    }

    /** Einen Durchgang abarbeiten (vom Message-Handler aufgerufen). */
    public function runChunk(string $jobId): void
    {
        $job = $this->get();
        if (null === $job || $job['id'] !== $jobId || !\in_array($job['state'], self::ACTIVE, true)) {
            return; // veraltete Nachricht (Job abgebrochen oder ersetzt)
        }
        if ('cancelling' === $job['state']) {
            $this->finish($job, 'cancelled');

            return;
        }
        if ('queued' === $job['state']) {
            $job['state'] = 'running';
            $job['startedAt'] = (new \DateTimeImmutable())->format(\DATE_ATOM);
            $this->save($job);
        }

        $base = ['fetched' => $job['fetched'], 'failed' => $job['failed']];
        $calls = 0;
        $result = $this->distance->fetch(
            null,
            null,
            self::CHUNK_SECONDS,
            null !== $job['refreshBefore'] ? new \DateTimeImmutable($job['refreshBefore']) : null,
            0,
            function (array $progress) use (&$job, $base, &$calls): bool {
                // Alle 25 Abfragen Fortschritt speichern und nachsehen, ob abgebrochen wurde.
                if (0 !== ++$calls % 25) {
                    return true;
                }
                $current = $this->get();
                if (null === $current || $current['id'] !== $job['id'] || 'cancelling' === $current['state']) {
                    return false;
                }
                $job = array_merge($current, [
                    'fetched' => $base['fetched'] + $progress['fetched'],
                    'failed' => $base['failed'] + $progress['failed'],
                    'remaining' => $progress['remaining'],
                ]);
                $this->save($job);

                return true;
            },
        );

        $current = $this->get();
        if (null === $current || $current['id'] !== $job['id']) {
            return;
        }
        $job = array_merge($current, [
            'fetched' => $base['fetched'] + $result['fetched'],
            'failed' => $base['failed'] + $result['failed'],
            'remaining' => $result['remaining'],
            'examples' => \array_slice([...$current['examples'], ...$result['examples']], 0, 5),
        ]);

        if (null !== $result['error']) {
            $job['error'] = $result['error'];
            $this->finish($job, 'failed');
        } elseif ($result['stopped'] || 'cancelling' === $job['state']) {
            $this->finish($job, 'cancelled');
        } elseif ($result['remaining'] > 0) {
            $this->save($job);
            $this->bus->dispatch(new FetchDistancesMessage($job['id']));
        } else {
            // Während des Laufs geänderte Adressen oder Gebiete: neu hinzugekommene Strecken gleich mit abfragen.
            $missing = $this->distance->status()['missing'];
            if ($missing > 0 && $missing !== ($job['followUpMissing'] ?? null)) {
                $job['followUpMissing'] = $missing;
                $job['total'] += $missing;
                $job['remaining'] = $missing;
                $this->save($job);
                $this->bus->dispatch(new FetchDistancesMessage($job['id']));

                return;
            }
            $this->finish($job, 'done');
        }
    }

    /** Der Starter hat die Meldung über das Ende gesehen. */
    public function markNotified(): void
    {
        $job = $this->get();
        if (null !== $job) {
            $job['notified'] = true;
            $this->save($job);
        }
    }

    private function finish(array $job, string $state): void
    {
        $job['state'] = $state;
        $job['finishedAt'] = (new \DateTimeImmutable())->format(\DATE_ATOM);
        $this->save($job);
    }

    private function save(array $job): void
    {
        $this->settings->set(self::SETTING, json_encode($job, \JSON_UNESCAPED_UNICODE | \JSON_THROW_ON_ERROR));
    }
}

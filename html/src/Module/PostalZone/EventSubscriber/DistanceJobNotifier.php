<?php

namespace App\Module\PostalZone\EventSubscriber;

use App\Module\Authentication\Entity\User;
use App\Module\PostalZone\Service\DistanceJob;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Informiert den Benutzer, der die Entfernungsabfrage gestartet hat, nach deren Ende einmalig per Meldung –
 * beim nächsten Seitenaufruf, egal auf welcher Seite.
 */
final class DistanceJobNotifier implements EventSubscriberInterface
{
    public function __construct(
        private readonly DistanceJob $job,
        private readonly Security $security,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach der Firewall (Priorität 8), damit der Benutzer bekannt ist.
        return [KernelEvents::REQUEST => ['onRequest', -10]];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('GET') || $request->isXmlHttpRequest()
            || $request->headers->has('Turbo-Frame') || !$request->hasSession()) {
            return;
        }
        $user = $this->security->getUser();
        if (!$user instanceof User) {
            return;
        }
        $job = $this->job->get();
        if (null === $job || $job['notified'] || null === $job['finishedAt'] || (int) $job['userId'] !== (int) $user->getId()) {
            return;
        }
        // Automatisch gestartete Abfragen melden sich nur bei einem Fehler, sonst käme nach jeder Änderung eine Meldung.
        if (($job['automatic'] ?? false) && 'failed' !== $job['state']) {
            return;
        }
        $session = $request->getSession();
        if (!$session instanceof FlashBagAwareSessionInterface) {
            return;
        }

        $count = static fn (int $n): string => number_format($n, 0, ',', '.');
        [$type, $message] = match ($job['state']) {
            'done' => ['success', sprintf('Alle Entfernungen sind aktuell: %s abgefragt%s.', $count($job['fetched']),
                $job['failed'] > 0 ? sprintf(', %s ohne Entfernung (PLZ nicht in der Entfernungsmatrix)', $count($job['failed'])) : '')],
            'cancelled' => ['warning', sprintf('Die Abfrage der Entfernungen wurde abgebrochen: %s abgefragt, %s offen.', $count($job['fetched'] + $job['failed']), $count($job['remaining']))],
            default => ['danger', sprintf('Die Abfrage der Entfernungen ist fehlgeschlagen: %s (%s abgefragt, %s offen).', $job['error'], $count($job['fetched'] + $job['failed']), $count($job['remaining']))],
        };
        $session->getFlashBag()->add($type, $message);
        $this->job->markNotified();
    }
}

<?php

namespace App\Module\Authentication\EventSubscriber;

use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Rolle ROLE_MAP_VIEWER ("nur Karte"): Solche Benutzer sehen ausschließlich die Karte-DE mit den PLZ-Details,
 * dazu ihr Konto und das Abmelden. Das Dashboard (Ziel nach der Anmeldung) leitet auf die Karte um, alles andere
 * wird abgelehnt. Hat der Benutzer zusätzlich ROLE_ZONE_EDIT oder ROLE_ADMIN, gilt die Einschränkung nicht.
 */
final class MapViewerAccessSubscriber implements EventSubscriberInterface
{
    public const ROLE = 'ROLE_MAP_VIEWER';

    /** Erlaubte Routen (Präfix). */
    private const ALLOWED = ['app_postal_area_map', 'app_authentication_login', 'app_authentication_account', '_logout_main', '_wdt', '_profiler'];

    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // Nach der Firewall (Priorität 8), damit der Benutzer bekannt ist.
        return [KernelEvents::REQUEST => ['onRequest', 0]];
    }

    public static function isMapViewerOnly(Security $security): bool
    {
        return $security->isGranted(self::ROLE) && !$security->isGranted('ROLE_ZONE_EDIT') && !$security->isGranted('ROLE_ADMIN');
    }

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || null === $this->security->getUser() || !self::isMapViewerOnly($this->security)) {
            return;
        }
        $route = (string) $event->getRequest()->attributes->get('_route', '');
        foreach (self::ALLOWED as $prefix) {
            if (str_starts_with($route, $prefix)) {
                return;
            }
        }
        if ('app_dashboard' === $route || '' === $route && '/' === $event->getRequest()->getPathInfo()) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_postal_area_map')));

            return;
        }

        throw new AccessDeniedHttpException('Mit der Berechtigung „nur Karte“ ist nur die Karte-DE verfügbar.');
    }
}

<?php

namespace App\Module\Authentication\EventSubscriber;

use App\Module\Authentication\Entity\User;
use App\Module\Authentication\Security\LoginLock;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Security\Core\Exception\AccountStatusException;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Event\LoginFailureEvent;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

/**
 * Zählt falsche Passwörter je Konto und sperrt nach LoginLock::MAX_ATTEMPTS Fehlversuchen (LoginLock::LOCK_MINUTES).
 * Eine erfolgreiche Anmeldung setzt den Zähler zurück. Versuche während einer Sperre zählen nicht weiter.
 */
final class LoginAttemptSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            LoginFailureEvent::class => 'onLoginFailure',
            LoginSuccessEvent::class => 'onLoginSuccess',
        ];
    }

    public function onLoginFailure(LoginFailureEvent $event): void
    {
        $exception = $event->getException();
        // Nur falsches Passwort zählen; gesperrte Konten (AccountStatusException) nicht noch weiter sperren.
        if ($exception instanceof AccountStatusException || !$exception instanceof BadCredentialsException) {
            return;
        }

        $identifier = $event->getPassport()?->getBadge(UserBadge::class)?->getUserIdentifier();
        if (null === $identifier || '' === $identifier) {
            return;
        }

        $user = $this->entityManager->getRepository(User::class)->findOneBy(['email' => mb_strtolower(trim($identifier))]);
        if (null === $user) {
            return; // unbekannte E-Mail-Adresse
        }

        if ($user->registerFailedLogin(LoginLock::MAX_ATTEMPTS, LoginLock::lockDuration())) {
            $this->logger->warning('Konto nach {attempts} Fehlversuchen gesperrt bis {until}.', [
                'attempts' => LoginLock::MAX_ATTEMPTS,
                'until' => $user->getLockedUntil()?->format(\DATE_ATOM),
                'user' => $user->getId(),
            ]);
        }
        $this->entityManager->flush();
    }

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if ($user instanceof User && (0 !== $user->getFailedLogins() || null !== $user->getLockedUntil())) {
            $user->resetLoginLock();
            $this->entityManager->flush();
        }
    }
}

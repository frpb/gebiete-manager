<?php

namespace App\Module\Authentication\Security;

use App\Module\Authentication\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Gesperrte Konten (zu viele Fehlversuche) werden abgewiesen, bevor das Passwort geprüft wird –
 * während der Sperre hilft also auch das richtige Passwort nicht.
 */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User || !$user->isLocked()) {
            return;
        }

        throw new CustomUserMessageAccountStatusException(
            'Zu viele Fehlversuche: Das Konto ist bis {{ time }} Uhr gesperrt. Bitte später erneut versuchen oder einen Administrator bitten, die Sperre aufzuheben.',
            ['{{ time }}' => $user->getLockedUntil()->setTimezone(new \DateTimeZone(date_default_timezone_get()))->format('H:i')],
        );
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}

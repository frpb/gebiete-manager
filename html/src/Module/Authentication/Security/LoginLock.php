<?php

namespace App\Module\Authentication\Security;

/**
 * Regeln der Anmeldesperre: nach MAX_ATTEMPTS falschen Passwörtern in Folge ist das Konto für LOCK_MINUTES gesperrt.
 * Ein Admin kann die Sperre in der Benutzerliste vorher aufheben.
 */
final class LoginLock
{
    public const MAX_ATTEMPTS = 3;
    public const LOCK_MINUTES = 15;

    public static function lockDuration(): \DateInterval
    {
        return new \DateInterval(sprintf('PT%dM', self::LOCK_MINUTES));
    }
}

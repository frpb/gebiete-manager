<?php

namespace App\Module\Country;

/**
 * Internationale Kfz-Länderkennzeichen (Unterscheidungszeichen, z. B. D, A, CH) je ISO-Code –
 * Vorschlagswert für das Länderkennzeichen eines Landes (Country::$plateCode).
 * Die Migration Version20261222100000 befüllt vorhandene Länder mit derselben Liste.
 * Großbritannien: GB (wie im Geo-Service, GEO.DORT_ORT.ORT_STAID), nicht das neuere UK.
 */
final class VehicleCountryCode
{
    public const BY_ISO = [
        'AD' => 'AND', 'AL' => 'AL', 'AM' => 'AM', 'AT' => 'A', 'AZ' => 'AZ', 'BA' => 'BIH', 'BE' => 'B', 'BG' => 'BG',
        'BY' => 'BY', 'CA' => 'CDN', 'CH' => 'CH', 'CN' => 'RC', 'CY' => 'CY', 'CZ' => 'CZ', 'DE' => 'D', 'DK' => 'DK',
        'EE' => 'EST', 'ES' => 'E', 'FI' => 'FIN', 'FO' => 'FO', 'FR' => 'F', 'GB' => 'GB', 'GE' => 'GE', 'GI' => 'GBZ',
        'GR' => 'GR', 'HR' => 'HR', 'HU' => 'H', 'IE' => 'IRL', 'IL' => 'IL', 'IS' => 'IS', 'IT' => 'I', 'JP' => 'J',
        'KZ' => 'KZ', 'LI' => 'FL', 'LT' => 'LT', 'LU' => 'L', 'LV' => 'LV', 'MA' => 'MA', 'MC' => 'MC', 'MD' => 'MD',
        'ME' => 'MNE', 'MK' => 'NMK', 'MT' => 'M', 'NL' => 'NL', 'NO' => 'N', 'PL' => 'PL', 'PT' => 'P', 'RO' => 'RO',
        'RS' => 'SRB', 'RU' => 'RUS', 'SE' => 'S', 'SI' => 'SLO', 'SK' => 'SK', 'SM' => 'RSM', 'TN' => 'TN', 'TR' => 'TR',
        'UA' => 'UA', 'US' => 'USA', 'VA' => 'V', 'XK' => 'RKS',
    ];

    public static function forIso(string $isoCode): ?string
    {
        return self::BY_ISO[strtoupper($isoCode)] ?? null;
    }
}

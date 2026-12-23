<?php

namespace App\Module\Distance\Service;

use App\Module\Country\VehicleCountryCode;
use App\Module\Setting\Service\AppSettings;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Straßenentfernung (km) zwischen zwei Orten. Zwei Dienste, Auswahl im Dashboard → Schnittstellen:
 *
 * 1. Interner Geo-Service (Standard; Stack "geo", ohne Anmeldung, nur im Docker-Netzwerk erreichbar):
 *      GET {Adresse}?von_land=D&von_plz=10115&von_ort=Berlin&bis_land=D&bis_plz=20095&bis_ort=Hamburg
 *      200 {"km": 280} · 404 {"error": "Von-/Bis-Adresse nicht gefunden …"} · 400 Pflichtparameter fehlen
 *    Land = Kfz-Länderkennzeichen (Länder → Länderkennzeichen, sonst VehicleCountryCode), Ort ist Pflicht.
 *
 * 2. Distance-API des OSL-Clearings (Gravitee):
 *      GET {Adresse}/?land_abs=DE&plz_abs=94209&land_empf=IT&plz_empf=20026
 *      Header x-gravitee-api-key: {Token}   (ohne "Bearer")
 *      Antwort u. a. distance (km), von_index/bis_index (-1 = PLZ nicht in der Matrix, distance unbrauchbar).
 *
 * Ändert sich eine Schnittstelle, ist nur diese Klasse anzupassen.
 */
final class DistanceApiClient
{
    /** @var array<string, string>|null ISO-Code => Länderkennzeichen aus der Länder-Tabelle */
    private ?array $plateCodes = null;

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly AppSettings $settings,
        private readonly Connection $connection,
    ) {
    }

    public function service(): string
    {
        return AppSettings::DISTANCE_SERVICE_OSL === $this->settings->get(AppSettings::DISTANCE_SERVICE)
            ? AppSettings::DISTANCE_SERVICE_OSL
            : AppSettings::DISTANCE_SERVICE_GEO;
    }

    /** Bezeichnung für Meldungen. */
    public function serviceLabel(): string
    {
        return AppSettings::DISTANCE_SERVICE_OSL === $this->service() ? 'Distance-API (OSL-Clearing)' : 'Geo-Service';
    }

    /** Geo-Service: immer (keine Anmeldung); OSL-Clearing: nur mit Token. */
    public function isConfigured(): bool
    {
        return AppSettings::DISTANCE_SERVICE_GEO === $this->service()
            || null !== $this->settings->getSecret(AppSettings::DISTANCE_API_TOKEN);
    }

    /**
     * @param string $fromCountry ISO-Code, z. B. DE
     * @param string $toCountry   ISO-Code
     *
     * @return array{km: ?int, error: ?string}  km null = keine verwendbare Entfernung (Grund in error)
     *
     * @throws DistanceApiException bei fehlender Konfiguration, Verbindungs- oder Anmeldefehlern (Abbruch sinnvoll)
     */
    public function distance(string $fromCountry, string $fromPlz, string $toCountry, string $toPlz, ?string $fromOrt = null, ?string $toOrt = null): array
    {
        return AppSettings::DISTANCE_SERVICE_OSL === $this->service()
            ? $this->oslDistance($fromCountry, $fromPlz, $toCountry, $toPlz)
            : $this->geoDistance($fromCountry, $fromPlz, $fromOrt, $toCountry, $toPlz, $toOrt);
    }

    /** @return array{km: ?int, error: ?string} */
    private function geoDistance(string $fromCountry, string $fromPlz, ?string $fromOrt, string $toCountry, string $toPlz, ?string $toOrt): array
    {
        $url = $this->settings->get(AppSettings::DISTANCE_GEO_URL, AppSettings::DISTANCE_GEO_URL_DEFAULT);
        $fromLand = $this->plateCode($fromCountry);
        $toLand = $this->plateCode($toCountry);
        if (null === $fromLand || null === $toLand) {
            return ['km' => null, 'error' => sprintf('Kein Länderkennzeichen für %s (Länder → Länderkennzeichen)', null === $fromLand ? $fromCountry : $toCountry)];
        }

        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['Accept' => 'application/json'],
                // Der Ort ist Pflicht, die Entfernung hängt aber an der PLZ; ohne Ort wird die PLZ übergeben.
                'query' => [
                    'von_land' => $fromLand, 'von_plz' => $fromPlz, 'von_ort' => self::ort($fromOrt, $fromPlz),
                    'bis_land' => $toLand, 'bis_plz' => $toPlz, 'bis_ort' => self::ort($toOrt, $toPlz),
                ],
                'timeout' => 20,
            ]);
            $status = $response->getStatusCode();
            $data = $response->toArray(false);
        } catch (\Throwable $exception) {
            throw new DistanceApiException(sprintf('Der Geo-Service (%s) ist nicht erreichbar: %s', $url, $exception->getMessage()), 0, $exception);
        }

        if ($status >= 500) {
            throw new DistanceApiException(sprintf('Der Geo-Service meldet einen Fehler (HTTP %d).', $status));
        }
        if (200 === $status && isset($data['km']) && is_numeric($data['km'])) {
            return ['km' => (int) $data['km'], 'error' => null];
        }
        $message = trim((string) ($data['error'] ?? ''));

        return ['km' => null, 'error' => mb_substr(('' !== $message ? $message : 'Keine Entfernung in der Antwort').sprintf(' (HTTP %d)', $status), 0, 250)];
    }

    /** @return array{km: ?int, error: ?string} */
    private function oslDistance(string $fromCountry, string $fromPlz, string $toCountry, string $toPlz): array
    {
        $token = $this->settings->getSecret(AppSettings::DISTANCE_API_TOKEN);
        if (null === $token) {
            throw new DistanceApiException('Für die Distance-API ist kein Token hinterlegt (Dashboard → Schnittstellen).');
        }
        $url = rtrim($this->settings->get(AppSettings::DISTANCE_API_URL, AppSettings::DISTANCE_API_URL_DEFAULT), '/').'/';

        try {
            $response = $this->httpClient->request('GET', $url, [
                'headers' => ['x-gravitee-api-key' => $token, 'Accept' => 'application/json'],
                'query' => ['land_abs' => $fromCountry, 'plz_abs' => $fromPlz, 'land_empf' => $toCountry, 'plz_empf' => $toPlz],
                'timeout' => 20,
            ]);
            $status = $response->getStatusCode();
            if (401 === $status || 403 === $status) {
                throw new DistanceApiException(sprintf('Die Distance-API lehnt den Token ab (HTTP %d). Bitte den Token im Dashboard prüfen.', $status));
            }
            if (422 === $status) {
                return ['km' => null, 'error' => 'Pflichtangabe fehlt (HTTP 422)'];
            }
            if (429 === $status || $status >= 500) {
                throw new DistanceApiException(sprintf('Die Distance-API ist gerade nicht verfügbar (HTTP %d).', $status));
            }
            if (200 !== $status) {
                return ['km' => null, 'error' => sprintf('HTTP %d', $status)];
            }
            $data = $response->toArray(false);
        } catch (DistanceApiException $exception) {
            throw $exception;
        } catch (\Throwable $exception) {
            throw new DistanceApiException('Die Distance-API ist nicht erreichbar: '.$exception->getMessage(), 0, $exception);
        }

        if (-1 === (int) ($data['von_index'] ?? 0)) {
            return ['km' => null, 'error' => sprintf('Absender-PLZ %s %s nicht in der Entfernungsmatrix', $fromCountry, $fromPlz)];
        }
        if (-1 === (int) ($data['bis_index'] ?? 0)) {
            return ['km' => null, 'error' => sprintf('Empfänger-PLZ %s %s nicht in der Entfernungsmatrix', $toCountry, $toPlz)];
        }
        if (!isset($data['distance']) || !is_numeric($data['distance'])) {
            $message = trim((string) ($data['errormsg'] ?? ''));

            return ['km' => null, 'error' => '' !== $message ? mb_substr($message, 0, 250) : 'Keine Entfernung in der Antwort'];
        }

        return ['km' => (int) round((float) $data['distance']), 'error' => null];
    }

    /** Länderkennzeichen aus der Länder-Tabelle (gepflegt), sonst das übliche Kfz-Kennzeichen. */
    private function plateCode(string $isoCode): ?string
    {
        if (null === $this->plateCodes) {
            try {
                $this->plateCodes = array_map('strval', $this->connection->fetchAllKeyValue(
                    'SELECT cnt_code, cnt_plate_code FROM scnt_country WHERE cnt_plate_code IS NOT NULL AND cnt_plate_code <> \'\'',
                ));
            } catch (\Throwable) {
                $this->plateCodes = []; // Spalte fehlt noch (Migration nicht gelaufen)
            }
        }

        return $this->plateCodes[strtoupper($isoCode)] ?? VehicleCountryCode::forIso($isoCode);
    }

private static function ort(?string $ort, string $plz): string
{
    // pzo_ort kann eine gekürzte Ortsliste sein ("Böhla, Ebersbach, … Lampert…"):
    // der Geo-Service bekommt nur den ersten Ort.
    $ort = explode(',', (string) $ort)[0];
    $ort = preg_replace('/[\s.…]+$/u', '', trim($ort)) ?? '';

    return '' !== $ort ? $ort : $plz;
}
}

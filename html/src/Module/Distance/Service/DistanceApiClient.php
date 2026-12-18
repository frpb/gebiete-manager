<?php

namespace App\Module\Distance\Service;

use App\Module\Setting\Service\AppSettings;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Distance-API des OSL-Clearings: Straßenentfernung (km, PTV-Matrix) zwischen zwei Orten über Land + PLZ.
 *
 *   GET {Adresse}/?land_abs=DE&plz_abs=94209&land_empf=IT&plz_empf=20026
 *   Header x-gravitee-api-key: {Token}   (ohne "Bearer")
 *   Antwort u. a. distance (km), von_index/bis_index (-1 = PLZ nicht in der Matrix, distance unbrauchbar).
 *
 * Adresse und Token kommen aus den Einstellungen (Dashboard → Schnittstellen). Ändert sich die Schnittstelle,
 * ist nur diese Klasse anzupassen.
 */
final class DistanceApiClient
{
    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly AppSettings $settings,
    ) {
    }

    public function isConfigured(): bool
    {
        return null !== $this->settings->getSecret(AppSettings::DISTANCE_API_TOKEN);
    }

    /**
     * @return array{km: ?int, error: ?string}  km null = keine verwendbare Entfernung (Grund in error)
     *
     * @throws DistanceApiException bei fehlender Konfiguration, Verbindungs- oder Anmeldefehlern (Abbruch sinnvoll)
     */
    public function distance(string $fromCountry, string $fromPlz, string $toCountry, string $toPlz): array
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
}

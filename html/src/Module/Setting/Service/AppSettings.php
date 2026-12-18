<?php

namespace App\Module\Setting\Service;

use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Einstellungen der Anwendung (Tabelle sapp_setting), im Dashboard von Administratoren gepflegt.
 *
 * Geheime Werte (z. B. API-Token) werden mit AES-256-GCM verschlüsselt gespeichert; der Schlüssel wird aus
 * APP_SECRET abgeleitet. Ändert sich APP_SECRET (oder läuft die Datenbank auf einem anderen System), lässt sich
 * der Wert nicht mehr lesen und muss neu eingetragen werden. Die Tabelle ist nicht Teil der Datensicherung.
 */
final class AppSettings
{
    public const DISTANCE_API_URL = 'distance_api_url';
    public const DISTANCE_API_TOKEN = 'distance_api_token';
    public const DISTANCE_API_URL_DEFAULT = 'https://api.oslportal.de/distance';

    /** Welcher Entfernungsdienst abgefragt wird: interner Geo-Service (Standard) oder Distance-API des OSL-Clearings. */
    public const DISTANCE_SERVICE = 'distance_service';
    public const DISTANCE_SERVICE_GEO = 'geo';
    public const DISTANCE_SERVICE_OSL = 'osl';

    /** Interner Geo-Service (Stack "geo", Container geo-web im Docker-Netzwerk distance-api), ohne Anmeldung. */
    public const DISTANCE_GEO_URL = 'distance_geo_url';
    public const DISTANCE_GEO_URL_DEFAULT = 'http://geo-web/distance';

    private const CIPHER = 'aes-256-gcm';
    private const PREFIX = 'enc:v1:';

    public function __construct(
        private readonly Connection $connection,
        #[Autowire('%kernel.secret%')]
        private readonly string $appSecret,
    ) {
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->row($key)['set_value'] ?? null;

        return null !== $value && '' !== $value ? (string) $value : $default;
    }

    public function set(string $key, ?string $value): void
    {
        $this->connection->executeStatement(
            'REPLACE INTO sapp_setting (set_key, set_value, set_updated_at) VALUES (?, ?, NOW())',
            [$key, $value],
        );
    }

    /** Geheimen Wert lesen; null = nicht hinterlegt oder nicht mehr entschlüsselbar (anderes APP_SECRET). */
    public function getSecret(string $key): ?string
    {
        $stored = $this->get($key);
        if (null === $stored || !str_starts_with($stored, self::PREFIX)) {
            return null;
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if (false === $raw || strlen($raw) < 12 + 16) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), self::CIPHER, $this->key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        return false === $plain ? null : $plain;
    }

    public function setSecret(string $key, ?string $value): void
    {
        if (null === $value || '' === $value) {
            $this->set($key, null);

            return;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($value, self::CIPHER, $this->key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        $this->set($key, self::PREFIX.base64_encode($iv.$tag.$cipher));
    }

    /**
     * Zustand eines geheimen Werts für die Anzeige (ohne den Wert selbst).
     *
     * @return array{stored: bool, readable: bool, updatedAt: ?\DateTimeImmutable}
     */
    public function secretStatus(string $key): array
    {
        $row = $this->row($key);
        $stored = null !== ($row['set_value'] ?? null) && '' !== $row['set_value'];

        return [
            'stored' => $stored,
            'readable' => $stored && null !== $this->getSecret($key),
            'updatedAt' => $stored ? new \DateTimeImmutable((string) $row['set_updated_at']) : null,
        ];
    }

    /** @return array{set_value: ?string, set_updated_at: string}|null */
    private function row(string $key): ?array
    {
        try {
            $row = $this->connection->fetchAssociative('SELECT set_value, set_updated_at FROM sapp_setting WHERE set_key = ?', [$key]);
        } catch (\Throwable) {
            return null; // Tabelle fehlt noch (Migration nicht gelaufen).
        }

        return false === $row ? null : $row;
    }

    private function key(): string
    {
        return hash('sha256', 'osl-app-settings|'.$this->appSecret, true);
    }
}

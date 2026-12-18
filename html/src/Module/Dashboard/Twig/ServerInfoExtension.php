<?php

namespace App\Module\Dashboard\Twig;

use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * server_versions(): PHP- und Apache-Version für die Fußzeile (nur Administratoren, siehe layout/app.html.twig).
 *
 * Apache: apache_get_version() liefert wegen "ServerTokens Prod" (docker/apache/security.conf) nur "Apache" –
 * dann wird die Version einmalig über "apache2 -v" bzw. "httpd -v" ermittelt und einen Tag zwischengespeichert.
 */
final class ServerInfoExtension extends AbstractExtension
{
    public function __construct(private readonly CacheInterface $appCache)
    {
    }

    public function getFunctions(): array
    {
        return [new TwigFunction('server_versions', $this->versions(...))];
    }

    /** @return array{php: string, apache: ?string} */
    public function versions(): array
    {
        return [
            'php' => PHP_VERSION,
            'apache' => $this->appCache->get('server_info_apache_'.md5(PHP_VERSION.PHP_OS_FAMILY), function (ItemInterface $item): ?string {
                $item->expiresAfter(86400);

                return $this->apacheVersion();
            }),
        ];
    }

    private function apacheVersion(): ?string
    {
        if (function_exists('apache_get_version') && is_string($version = apache_get_version()) && 1 === preg_match('~Apache/(\d+(?:\.\d+)+)~', $version, $match)) {
            return $match[1];
        }
        if (!function_exists('exec')) {
            return null;
        }
        $candidates = ['/usr/sbin/apache2', '/usr/sbin/httpd', 'apache2', 'httpd'];
        if ('Windows' === PHP_OS_FAMILY) {
            // XAMPP: Apache liegt neben dem PHP-Ordner.
            $candidates = [dirname(PHP_BINARY ?: 'C:\xampp\php\php.exe', 2).'\apache\bin\httpd.exe', 'httpd.exe'];
        }
        foreach ($candidates as $binary) {
            if (str_contains($binary, '/') || str_contains($binary, '\\')) {
                if (!is_file($binary)) {
                    continue;
                }
            }
            $output = [];
            @exec(escapeshellarg($binary).' -v 2>&1', $output);
            if (1 === preg_match('~Apache/(\d+(?:\.\d+)+)~', implode("\n", $output), $match)) {
                return $match[1];
            }
        }

        return null;
    }
}

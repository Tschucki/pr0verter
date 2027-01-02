<?php

declare(strict_types=1);

namespace App\Services;

use Closure;

/**
 * Keeps yt-dlp away from the server's own network.
 *
 * yt-dlp downloads whatever a URL points to, from the worker. Without this
 * check a visitor could fetch files from services on the server or in its
 * private network (databases, Reverb, cloud metadata) and get them back as a
 * "raw download". Only public http(s) addresses on the usual ports pass.
 *
 * This check only sees the address the visitor typed. Redirects, embedded
 * videos and DNS answers that change later are up to the DownloadProxyServer,
 * which asks publicAddresses() for every connection yt-dlp opens.
 */
class UrlGuard
{
    private const BLOCKED_HOST_SUFFIXES = ['localhost', '.localhost', '.local', '.internal', '.lan', '.home.arpa'];

    /**
     * @var Closure(string): list<string>
     */
    private Closure $resolver;

    /**
     * @param  (Closure(string): list<string>)|null  $resolver  Returns all IPv4 and IPv6 addresses of a host.
     */
    public function __construct(?Closure $resolver = null)
    {
        $this->resolver = $resolver ?? self::resolveWithDns(...);
    }

    public static function isPublicAddress(string $address): bool
    {
        if (filter_var($address, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        // IPv4 embedded in IPv6 (::ffff:127.0.0.1, 64:ff9b::7f00:1, 2002:7f00:1::)
        // is judged by the IPv4 address it reaches.
        $embedded = self::embeddedIpv4($address);

        if ($embedded !== null && ! self::isPublicAddress($embedded)) {
            return false;
        }

        // Excludes private, loopback, link-local, reserved, CGNAT and documentation ranges.
        return filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }

    /**
     * Null when the URL may be downloaded, otherwise the reason for the user.
     */
    public function check(string $url): ?string
    {
        if (strlen($url) > 2048 || preg_match('/[\s\x00-\x1F\x7F]/', $url) === 1) {
            return 'Die URL ist ungültig.';
        }

        $parts = parse_url($url);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return 'Die URL ist ungültig.';
        }

        if (! in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return 'Nur http- und https-Adressen werden unterstützt.';
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return 'URLs mit Zugangsdaten werden nicht unterstützt.';
        }

        if (isset($parts['port']) && ! in_array($parts['port'], (array) config('converter.download.allowed_ports'), true)) {
            return 'Dieser Port wird nicht unterstützt.';
        }

        if (trim($parts['host'], '[].') === '') {
            return 'Die URL ist ungültig.';
        }

        return match ($this->publicAddresses($parts['host'])) {
            null => 'Diese Adresse ist nicht erreichbar.',
            [] => 'Die Adresse konnte nicht aufgelöst werden.',
            default => null,
        };
    }

    /**
     * All addresses of a host. Null when the host or one of its addresses is
     * off limits, an empty list when it cannot be resolved.
     *
     * @return list<string>|null
     */
    public function publicAddresses(string $host): ?array
    {
        $host = strtolower(rtrim(trim($host, '[]'), '.'));

        foreach (self::BLOCKED_HOST_SUFFIXES as $suffix) {
            if ($host === ltrim($suffix, '.') || str_ends_with($host, $suffix)) {
                return null;
            }
        }

        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== false
            ? [$host]
            : ($this->resolver)($host);

        foreach ($addresses as $address) {
            if (! self::isPublicAddress($address)) {
                return null;
            }
        }

        return $addresses;
    }

    public function isAllowed(string $url): bool
    {
        return $this->check($url) === null;
    }

    private static function embeddedIpv4(string $address): ?string
    {
        if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return null;
        }

        $packed = inet_pton($address);

        if ($packed === false || strlen($packed) !== 16) {
            return null;
        }

        $hex = bin2hex($packed);

        $tail = match (true) {
            // ::ffff:a.b.c.d (mapped) and ::a.b.c.d (compatible)
            str_starts_with($hex, '00000000000000000000ffff'),
            str_starts_with($hex, '000000000000000000000000') => substr($packed, 12, 4),
            // 64:ff9b::/96 (NAT64)
            str_starts_with($hex, '0064ff9b0000000000000000') => substr($packed, 12, 4),
            // 2002::/16 (6to4)
            str_starts_with($hex, '2002') => substr($packed, 2, 4),
            default => null,
        };

        return $tail !== null ? inet_ntop($tail) ?: null : null;
    }

    /**
     * @return list<string>
     */
    private static function resolveWithDns(string $host): array
    {
        $addresses = [];

        foreach ([DNS_A, DNS_AAAA] as $type) {
            $records = @dns_get_record($host, $type);

            foreach ($records ?: [] as $record) {
                if (isset($record['ip'])) {
                    $addresses[] = $record['ip'];
                }

                if (isset($record['ipv6'])) {
                    $addresses[] = $record['ipv6'];
                }
            }
        }

        // dns_get_record skips /etc/hosts, which gethostbynamel reads.
        foreach (gethostbynamel($host) ?: [] as $address) {
            $addresses[] = $address;
        }

        return array_values(array_unique($addresses));
    }
}

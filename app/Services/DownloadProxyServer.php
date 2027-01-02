<?php

declare(strict_types=1);

namespace App\Services;

use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;
use Throwable;

use function React\Promise\reject;

/**
 * A small HTTP proxy that only reaches the public internet.
 *
 * It looks the host up itself and connects to exactly the address it has
 * checked. A redirect or a DNS answer that changes in between therefore leads
 * nowhere, which a check of the URL before the download cannot promise.
 */
final class DownloadProxyServer
{
    /** Read by ConversionFailure, yt-dlp repeats it in its error. */
    public const BLOCKED_REASON = 'Blocked address';

    private const MAX_HEADER_BYTES = 65536;

    /** @var array<string, list<string>|null> */
    private array $addresses = [];

    /** @var list<string> */
    private array $ownAddresses;

    private bool $prefersIpv6;

    /**
     * @param  list<int>  $webPorts  Low ports that may be used. Everything from 1024 up is open, video hosts use those.
     * @param  int|null  $family  4 or 6 to use only that IP version.
     * @param  list<string>|null  $ownAddresses  The server's own addresses.
     */
    public function __construct(
        private readonly UrlGuard $guard,
        private readonly ConnectorInterface $connector,
        private readonly array $webPorts = [80, 443],
        private readonly ?int $family = null,
        ?array $ownAddresses = null,
    ) {
        $this->ownAddresses = $ownAddresses ?? self::interfaceAddresses();
        $this->prefersIpv6 = self::hasPublicIpv6();
    }

    public function handle(ConnectionInterface $client): void
    {
        $buffer = '';

        $onData = function (string $chunk) use (&$buffer, &$onData, $client): void {
            $buffer .= $chunk;
            $end = strpos($buffer, "\r\n\r\n");

            if ($end === false) {
                if (strlen($buffer) > self::MAX_HEADER_BYTES) {
                    self::refuse($client, 431, 'Request Header Fields Too Large');
                }

                return;
            }

            $client->removeListener('data', $onData);
            $client->pause();

            $this->open($client, substr($buffer, 0, $end), substr($buffer, $end + 4));
        };

        $client->on('data', $onData);
    }

    /**
     * One request per connection: the client may use the next one for another
     * host, and that host has to be checked as well.
     *
     * @param  list<string>  $lines
     */
    private static function forwardedHeaders(array $lines): string
    {
        $headers = array_filter(
            $lines,
            static fn (string $line): bool => preg_match('/^(connection|proxy-[a-z-]+|keep-alive)\s*:/i', $line) !== 1,
        );

        return implode("\r\n", [...$headers, 'Connection: close']) . "\r\n";
    }

    private static function join(ConnectionInterface $client, ConnectionInterface $server): void
    {
        $client->pipe($server);
        $server->pipe($client);

        // pipe() only passes on a regular end.
        $client->on('close', $server->close(...));
        $server->on('close', static function () use ($client): void {
            $client->end();
        });

        // Paused since its request was read.
        $client->resume();
    }

    private static function refuse(ConnectionInterface $client, int $status, string $reason): void
    {
        $client->end("HTTP/1.1 {$status} {$reason}\r\nContent-Length: 0\r\nConnection: close\r\n\r\n");
    }

    /**
     * @return list<string>
     */
    private static function interfaceAddresses(): array
    {
        $addresses = [];

        foreach (net_get_interfaces() ?: [] as $interface) {
            foreach ($interface['unicast'] ?? [] as $unicast) {
                if (isset($unicast['address'])) {
                    $addresses[] = $unicast['address'];
                }
            }
        }

        return $addresses;
    }

    /**
     * Opening a UDP socket sends nothing, it only asks for the route.
     */
    private static function hasPublicIpv6(): bool
    {
        $socket = @stream_socket_client('udp://[2001:4860:4860::8888]:53', $code, $message, 1);

        if ($socket === false) {
            return false;
        }

        $local = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return UrlGuard::isPublicAddress(trim(substr($local, 0, (int) strrpos($local, ':')), '[]'));
    }

    private function open(ConnectionInterface $client, string $head, string $body): void
    {
        $lines = explode("\r\n", $head);

        if (preg_match('#^([A-Z]+) (\S+) HTTP/1\.[01]$#', array_shift($lines), $request) !== 1) {
            self::refuse($client, 400, 'Bad Request');

            return;
        }

        [, $method, $target] = $request;
        $isTunnel = $method === 'CONNECT';
        $path = '';

        if (! $isTunnel) {
            if (preg_match('~^http://([^/?#]+)([^#]*)~i', $target, $url) !== 1) {
                self::refuse($client, 400, 'Bad Request');

                return;
            }

            $target = preg_replace('/^.*@/', '', $url[1]);
            $path = str_starts_with($url[2], '/') ? $url[2] : '/' . $url[2];
        }

        if (preg_match('/^(\[[0-9a-f:.]+\]|[^:\[\]]+)(?::(\d{1,5}))?$/i', $target, $authority) !== 1) {
            self::refuse($client, 400, 'Bad Request');

            return;
        }

        $port = (int) ($authority[2] ?? 80);
        $addresses = $this->addressesFor($authority[1], $port);

        if ($addresses === null) {
            self::refuse($client, 403, self::BLOCKED_REASON);

            return;
        }

        $this->connect($addresses, $port)->then(
            function (ConnectionInterface $server) use ($client, $isTunnel, $method, $path, $lines, $body): void {
                if ($isTunnel) {
                    $client->write("HTTP/1.1 200 Connection established\r\n\r\n");
                } else {
                    $server->write("{$method} {$path} HTTP/1.1\r\n" . self::forwardedHeaders($lines) . "\r\n");
                }

                if ($body !== '') {
                    $server->write($body);
                }

                self::join($client, $server);
            },
            static fn (Throwable $e) => self::refuse($client, 502, 'Bad Gateway'),
        );
    }

    /**
     * @return list<string>|null Null when the address is off limits.
     */
    private function addressesFor(string $host, int $port): ?array
    {
        if ($port > 65535 || ($port < 1024 && ! in_array($port, $this->webPorts, true))) {
            return null;
        }

        $host = strtolower($host);

        if (! array_key_exists($host, $this->addresses)) {
            $addresses = $this->guard->publicAddresses($host);

            // An outage of the DNS server must not stick.
            if ($addresses === []) {
                return [];
            }

            $this->addresses[$host] = $addresses;
        }

        $addresses = $this->addresses[$host];

        if ($addresses === null) {
            return null;
        }

        // The firewall does not see what the server sends to itself, so a
        // database would answer here. The website itself stays reachable.
        if (! in_array($port, $this->webPorts, true) && array_intersect($addresses, $this->ownAddresses) !== []) {
            return null;
        }

        return $this->sort($addresses);
    }

    /**
     * In the order the system would try them.
     *
     * @param  list<string>  $addresses
     * @return list<string>
     */
    private function sort(array $addresses): array
    {
        $ipv6 = array_values(array_filter($addresses, static fn (string $address): bool => str_contains($address, ':')));
        $ipv4 = array_values(array_diff($addresses, $ipv6));

        return match (true) {
            $this->family === 4 => $ipv4,
            $this->family === 6 => $ipv6,
            $this->prefersIpv6 => [...$ipv6, ...$ipv4],
            default => [...$ipv4, ...$ipv6],
        };
    }

    /**
     * Tries one address after the other.
     *
     * @param  list<string>  $addresses
     * @return PromiseInterface<ConnectionInterface>
     */
    private function connect(array $addresses, int $port): PromiseInterface
    {
        $address = array_shift($addresses);

        if ($address === null) {
            return reject(new \RuntimeException('No address left to try.'));
        }

        $connection = $this->connector->connect(
            'tcp://' . (str_contains($address, ':') ? "[{$address}]" : $address) . ':' . $port,
        );

        return $addresses === []
            ? $connection
            : $connection->then(null, fn (): PromiseInterface => $this->connect($addresses, $port));
    }
}

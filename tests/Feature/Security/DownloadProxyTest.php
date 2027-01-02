<?php

declare(strict_types=1);

use App\Services\DownloadProxy;
use App\Services\DownloadProxyServer;
use App\Services\UrlGuard;
use App\ValueObjects\ConversionFailure;
use React\EventLoop\StreamSelectLoop;
use React\Promise\PromiseInterface;
use React\Socket\ConnectionInterface;
use React\Socket\ConnectorInterface;
use React\Socket\TcpConnector;
use React\Socket\TcpServer;

use function React\Promise\reject;

/**
 * Sends one request through the proxy. Every address it connects to is the
 * same local test server, which answers with what it received.
 *
 * @param  array<string, list<string>>  $hosts  What the hosts resolve to.
 * @param  list<string>  $unreachable
 * @param  list<string>  $ownAddresses
 * @return array{response: string, connections: list<string>}
 */
function throughDownloadProxy(string $request, array $hosts = [], array $unreachable = [], ?int $family = 4, array $ownAddresses = []): array
{
    $loop = new StreamSelectLoop;

    $target = new TcpServer('127.0.0.1:0', $loop);
    $target->on('connection', static function (ConnectionInterface $connection): void {
        $connection->on('data', static fn (string $data) => $connection->end("Received:\n" . $data));
    });

    $connector = new class(new TcpConnector($loop), (string) $target->getAddress(), $unreachable) implements ConnectorInterface
    {
        /** @var list<string> */
        public array $connections = [];

        public function __construct(private TcpConnector $connector, private string $target, private array $unreachable) {}

        public function connect($uri): PromiseInterface
        {
            $this->connections[] = $uri;

            return in_array($uri, $this->unreachable, true)
                ? reject(new RuntimeException('Connection refused'))
                : $this->connector->connect($this->target);
        }
    };

    $proxy = new DownloadProxyServer(
        new UrlGuard(static fn (string $host): array => $hosts[$host] ?? []),
        $connector,
        family: $family,
        ownAddresses: $ownAddresses,
    );
    $server = new TcpServer('127.0.0.1:0', $loop);
    $server->on('connection', $proxy->handle(...));

    $response = '';
    (new TcpConnector($loop))->connect((string) $server->getAddress())->then(
        static function (ConnectionInterface $client) use ($request, $loop, &$response): void {
            $isTunnel = str_starts_with($request, 'CONNECT');
            $client->write($request);
            $client->on('data', static function (string $data) use (&$response, &$isTunnel, $client): void {
                $response .= $data;

                if ($isTunnel && str_starts_with($response, 'HTTP/1.1 200')) {
                    $isTunnel = false;
                    $client->write('encrypted');
                }
            });
            $client->on('close', $loop->stop(...));
        },
    );
    $loop->addTimer(5, $loop->stop(...));
    $loop->run();

    return ['response' => $response, 'connections' => $connector->connections];
}

it('passes requests on to the address it checked', function (): void {
    $result = throughDownloadProxy(
        "GET http://video.example/clip.mp4?a=1 HTTP/1.1\r\nHost: video.example\r\nRange: bytes=0-\r\nProxy-Connection: keep-alive\r\nConnection: keep-alive\r\n\r\n",
        ['video.example' => ['93.184.215.14']],
    );

    expect($result['connections'])->toBe(['tcp://93.184.215.14:80'])
        ->and($result['response'])->toBe(
            "Received:\nGET /clip.mp4?a=1 HTTP/1.1\r\nHost: video.example\r\nRange: bytes=0-\r\nConnection: close\r\n\r\n"
        );
});

it('tunnels encrypted connections', function (): void {
    $result = throughDownloadProxy(
        "CONNECT video.example:443 HTTP/1.1\r\nHost: video.example:443\r\n\r\n",
        ['video.example' => ['93.184.215.14']],
    );

    expect($result['connections'])->toBe(['tcp://93.184.215.14:443'])
        ->and($result['response'])->toBe("HTTP/1.1 200 Connection established\r\n\r\nReceived:\nencrypted");
});

it('refuses addresses that are not public', function (string $request): void {
    $result = throughDownloadProxy($request . " HTTP/1.1\r\n\r\n", [
        'inside.example' => ['10.0.0.5'],
        'mixed.example' => ['93.184.215.14', '127.0.0.1'],
        'own.example' => ['93.184.215.14'],
    ], ownAddresses: ['93.184.215.14']);

    expect($result['connections'])->toBe([])
        ->and($result['response'])->toStartWith('HTTP/1.1 403 Blocked address');
})->with([
    'loopback' => 'GET http://127.0.0.1/',
    'loopback tunnel' => 'CONNECT 127.0.0.1:443',
    'IPv6 loopback' => 'CONNECT [::1]:443',
    'IPv4 inside IPv6' => 'GET http://[::ffff:169.254.169.254]/latest/meta-data',
    'cloud metadata' => 'GET http://169.254.169.254/latest/meta-data',
    'name of this machine' => 'GET http://localhost:6379/',
    'name with a private address' => 'GET http://inside.example/',
    'name with one private address' => 'CONNECT mixed.example:443',
    'credentials in front of the host' => 'GET http://video.example@127.0.0.1/',
    'mail server' => 'GET http://93.184.215.15:25/',
    'database on the own public address' => 'GET http://own.example:3306/',
]);

it('reaches video servers on high ports and the own website', function (): void {
    $hosts = ['cdn.example' => ['93.184.215.14']];

    expect(throughDownloadProxy("CONNECT cdn.example:8443 HTTP/1.1\r\n\r\n", $hosts)['connections'])->toBe(['tcp://93.184.215.14:8443'])
        ->and(throughDownloadProxy("CONNECT cdn.example:443 HTTP/1.1\r\n\r\n", $hosts, ownAddresses: ['93.184.215.14'])['connections'])
        ->toBe(['tcp://93.184.215.14:443']);
});

it('tries the next address when one does not answer', function (): void {
    $hosts = ['video.example' => ['93.184.215.14', '93.184.215.15']];
    $request = "GET http://video.example/ HTTP/1.1\r\n\r\n";

    $result = throughDownloadProxy($request, $hosts, ['tcp://93.184.215.14:80']);

    expect($result['connections'])->toBe(['tcp://93.184.215.14:80', 'tcp://93.184.215.15:80'])
        ->and($result['response'])->toStartWith('Received:')
        ->and(throughDownloadProxy($request, $hosts, ['tcp://93.184.215.14:80', 'tcp://93.184.215.15:80'])['response'])
        ->toStartWith('HTTP/1.1 502');
});

it('keeps to the IP version from the yt-dlp config', function (int $family, string $expected): void {
    $result = throughDownloadProxy(
        "CONNECT video.example:443 HTTP/1.1\r\n\r\n",
        ['video.example' => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c']],
        family: $family,
    );

    expect($result['connections'])->toBe([$expected]);
})->with([
    [4, 'tcp://93.184.215.14:443'],
    [6, 'tcp://[2606:2800:21f:cb07:6820:80da:af6b:8b2c]:443'],
]);

it('answers broken requests', function (string $request): void {
    expect(throughDownloadProxy($request)['response'])->toStartWith('HTTP/1.1 4');
})->with([
    'no proxy request' => "GET / HTTP/1.1\r\n\r\n",
    'other scheme' => "GET ftp://video.example/ HTTP/1.1\r\n\r\n",
    'no HTTP' => "hello\r\n\r\n",
    'endless header' => str_repeat('a', 70000),
]);

it('runs as its own process and ends with the download', function (): void {
    $proxy = DownloadProxy::start();

    $request = static function () use ($proxy): array {
        $curl = curl_init('http://127.0.0.1:3306/');
        $reason = '';
        curl_setopt_array($curl, [
            CURLOPT_PROXY => $proxy->url,
            CURLOPT_NOPROXY => '',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 5,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$reason): int {
                $reason = $reason ?: trim($line);

                return strlen($line);
            },
        ]);
        curl_exec($curl);

        return [curl_errno($curl), $reason];
    };

    expect($request())->toBe([0, 'HTTP/1.1 403 Blocked address']);

    $proxy->stop();

    expect($request()[0])->toBe(CURLE_COULDNT_CONNECT);
});

it('tells the user that the address is off limits', function (): void {
    $failure = ConversionFailure::fromDownloadError('[generic] x: Unable to download webpage: HTTP Error 403: Blocked address');

    expect($failure->message)->toBe('Diese Adresse ist nicht erreichbar.');
});

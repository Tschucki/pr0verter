<?php

declare(strict_types=1);

/*
 * The proxy yt-dlp has to go through, see App\Services\DownloadProxy. Runs
 * without the framework, because one starts for every download.
 *
 * Prints its port and ends when its parent closes STDIN or dies.
 */

use App\Services\DownloadProxyServer;
use App\Services\UrlGuard;
use React\EventLoop\Loop;
use React\Socket\TcpConnector;
use React\Socket\TcpServer;
use React\Socket\TimeoutConnector;
use React\Stream\ReadableResourceStream;

// Nobody reads the output after the port, and a full pipe would block.
ini_set('display_errors', '0');
ini_set('log_errors', '0');

require dirname(__DIR__) . '/vendor/autoload.php';

/** @var array{source: string|null, family: int|null, ports: list<int>} $options */
$options = json_decode($argv[1] ?? '', true, 4, JSON_THROW_ON_ERROR);

$source = $options['source'];
$context = $source === null ? [] : ['bindto' => (str_contains($source, ':') ? "[{$source}]" : $source) . ':0'];

$proxy = new DownloadProxyServer(
    new UrlGuard,
    new TimeoutConnector(new TcpConnector(null, $context), 10.0),
    $options['ports'],
    $options['family'],
);

$server = new TcpServer('127.0.0.1:0');
$server->on('connection', $proxy->handle(...));

$parent = new ReadableResourceStream(STDIN);
$parent->on('close', static function (): void {
    Loop::stop();
});

fwrite(STDOUT, 'port=' . parse_url((string) $server->getAddress(), PHP_URL_PORT) . "\n");

Loop::run();

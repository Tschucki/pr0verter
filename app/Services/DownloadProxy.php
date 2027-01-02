<?php

declare(strict_types=1);

namespace App\Services;

use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the proxy (DownloadProxyServer) next to one yt-dlp download.
 */
final class DownloadProxy
{
    private const START_TIMEOUT_SECONDS = 15;

    private const PORT = '/^port=(\d+)$/m';

    private function __construct(
        private readonly Process $process,
        private readonly InputStream $input,
        public readonly string $url,
    ) {}

    /**
     * @param  string|null  $source  Local address to connect from.
     * @param  int|null  $family  4 or 6 to use only that IP version.
     */
    public static function start(?string $source = null, ?int $family = null): self
    {
        // Stays open as long as this process lives. Its end stops the proxy,
        // even when Horizon kills the worker.
        $input = new InputStream;

        $process = new Process([
            (new PhpExecutableFinder)->find(false) ?: 'php',
            base_path('bin/download-proxy.php'),
            json_encode([
                'source' => $source,
                'family' => $family,
                'ports' => array_values((array) config('converter.download.allowed_ports')),
            ], JSON_THROW_ON_ERROR),
        ]);
        $process->setInput($input);
        $process->setTimeout(self::START_TIMEOUT_SECONDS);
        $process->start();

        try {
            $process->waitUntil(static fn (string $type, string $output): bool => $type === Process::OUT && preg_match(self::PORT, $output) === 1);
        } catch (ProcessTimedOutException) {
            // Handled below: there is no port.
        }

        if (preg_match(self::PORT, $process->getOutput(), $port) !== 1) {
            $process->stop(0);

            // Without the proxy yt-dlp could reach the internal network.
            throw new RuntimeException('The download proxy did not start: ' . trim($process->getErrorOutput()));
        }

        $process->setTimeout(null);

        return new self($process, $input, "http://127.0.0.1:{$port[1]}");
    }

    public function stop(): void
    {
        $this->input->close();
        $this->process->stop(1);
    }
}

<?php

declare(strict_types=1);

namespace App\ValueObjects;

use App\Services\DownloadProxyServer;
use ProtoneMedia\LaravelFFMpeg\Exporters\EncodingException;
use Throwable;

/**
 * Why a conversion failed, in two parts: a short German message the user sees
 * and technical details (yt-dlp or FFmpeg output, exception) that stay on the
 * server for diagnosis.
 *
 * "expected" failures come from the source (private video, broken file); they
 * are logged but not reported as application errors.
 */
final readonly class ConversionFailure
{
    public const DETAILS_MAX_LENGTH = 4000;

    public const GENERIC_DOWNLOAD_MESSAGE = 'Beim Download ist ein Fehler aufgetreten.';

    public const GENERIC_ENCODING_MESSAGE = 'Beim Konvertieren ist ein Fehler aufgetreten.';

    /**
     * yt-dlp error fragments (case-insensitive) and the message shown for them.
     * The first match wins, so specific patterns come before general ones.
     */
    private const DOWNLOAD_PATTERNS = [
        DownloadProxyServer::BLOCKED_REASON => 'Diese Adresse ist nicht erreichbar.',
        'Unsupported URL' => 'Diese Seite wird nicht unterstützt.',
        'DRM protection' => 'Das Video ist kopiergeschützt (DRM) und kann nicht heruntergeladen werden.',
        'age-restricted' => 'Das Video ist altersbeschränkt und kann nicht heruntergeladen werden.',
        'confirm your age' => 'Das Video ist altersbeschränkt und kann nicht heruntergeladen werden.',
        'age-verification' => 'Das Video ist altersbeschränkt und kann nicht heruntergeladen werden.',
        'authentication is required' => 'Die Seite verlangt eine Anmeldung, das Video kann nicht heruntergeladen werden.',
        'login required' => 'Die Seite verlangt eine Anmeldung, das Video kann nicht heruntergeladen werden.',
        'Sign in to confirm' => 'Die Seite verlangt eine Anmeldung, das Video kann nicht heruntergeladen werden.',
        'Requested format is not available' => 'Für dieses Video wurde kein ladbares Format gefunden. Versuch es später noch einmal.',
        'There is no video in this post' => 'In diesem Beitrag ist kein Video.',
        'No video formats found' => 'In diesem Beitrag ist kein Video.',
        'is not a valid URL' => 'Das ist keine gültige URL.',
        'Private video' => 'Das Video ist privat oder nicht mehr verfügbar.',
        'Video unavailable' => 'Das Video ist privat oder nicht mehr verfügbar.',
        'is unavailable' => 'Das Video ist privat oder nicht mehr verfügbar.',
        "isn't available" => 'Das Video ist privat oder nicht mehr verfügbar.',
        'has been removed' => 'Das Video ist privat oder nicht mehr verfügbar.',
        'HTTP Error 404' => 'Unter dieser URL wurde nichts gefunden.',
        'HTTP Error 403' => 'Die Seite blockiert den Download.',
        'HTTP Error 429' => 'Die Seite lässt gerade keine Downloads zu. Versuch es später noch einmal.',
        'downloaded file is empty' => 'Die heruntergeladene Datei ist leer.',
        'File name too long' => 'Der Dateiname der Quelle ist zu lang.',
        'please report this issue' => 'Die Seite hat unerwartet geantwortet und kann gerade nicht gelesen werden.',
        'Unable to download webpage' => 'Die Seite konnte nicht geladen werden.',
        'Unable to extract' => 'Die Seite hat unerwartet geantwortet und kann gerade nicht gelesen werden.',
    ];

    /**
     * FFmpeg error output fragments (case-insensitive), the message shown for
     * them and whether the source caused it.
     *
     * @var array<string, array{0: string, 1: bool}>
     */
    private const ENCODING_PATTERNS = [
        'No space left on device' => ['Auf dem Server ist gerade kein Speicherplatz frei. Versuch es später noch einmal.', false],
        'does not contain any stream' => ['Die Datei enthält keine verwertbare Video- oder Tonspur.', true],
        'matches no streams' => ['Die Datei enthält keine verwertbare Video- oder Tonspur.', true],
        'Invalid data found when processing input' => ['Die Datei ist beschädigt oder kein gültiges Video.', true],
        'moov atom not found' => ['Die Datei ist beschädigt oder kein gültiges Video.', true],
        'Unable to probe' => ['Die Datei ist beschädigt oder kein gültiges Video.', true],
    ];

    public function __construct(
        public string $message,
        public ?string $details = null,
        public bool $expected = false,
    ) {}

    /**
     * An error yt-dlp printed. Always expected: the source refused, not us.
     */
    public static function fromDownloadError(string $error): self
    {
        foreach (self::DOWNLOAD_PATTERNS as $fragment => $message) {
            if (stripos($error, $fragment) !== false) {
                return new self($message, $error, expected: true);
            }
        }

        return new self(self::GENERIC_DOWNLOAD_MESSAGE, $error, expected: true);
    }

    /**
     * Anything thrown while encoding. FFmpeg's error output says more than the
     * exception message, so its last lines go into the details.
     */
    public static function fromEncodingException(Throwable $exception): self
    {
        $errorOutput = $exception instanceof EncodingException ? $exception->getErrorOutput() : null;
        $haystack = ($errorOutput ?? '') . "\n" . $exception->getMessage();

        // The decorated message repeats the whole FFmpeg output, banner and
        // progress lines included, so the command and the filtered tail stand
        // in for it.
        $details = $errorOutput !== null && $errorOutput !== ''
            ? $exception::class . "\nCommand: " . $exception->getCommand() . "\n\nFFmpeg:\n" . self::relevantFfmpegLines($errorOutput)
            : self::describe($exception);

        foreach (self::ENCODING_PATTERNS as $fragment => [$message, $expected]) {
            if (stripos($haystack, $fragment) !== false) {
                return new self($message, $details, $expected);
            }
        }

        return new self(self::GENERIC_ENCODING_MESSAGE, $details);
    }

    public static function fromException(Throwable $exception, string $message, bool $expected = false): self
    {
        return new self($message, self::describe($exception), $expected);
    }

    public static function describe(Throwable $exception): string
    {
        $description = $exception::class . ': ' . $exception->getMessage();

        $previous = $exception->getPrevious();
        if ($previous !== null && $previous->getMessage() !== $exception->getMessage()) {
            $description .= "\nCaused by " . $previous::class . ': ' . $previous->getMessage();
        }

        return $description;
    }

    /**
     * FFmpeg prints its banner, stream info and progress before the error, so
     * only the tail without progress lines is kept.
     */
    private static function relevantFfmpegLines(string $errorOutput): string
    {
        $lines = preg_split('/\R/', $errorOutput) ?: [];

        $lines = array_filter(
            array_map('trim', $lines),
            static fn (string $line): bool => $line !== ''
                && ! str_starts_with($line, 'frame=')
                && ! str_starts_with($line, 'size=')
                && ! str_starts_with($line, 'Press [q]'),
        );

        return implode("\n", array_slice($lines, -15));
    }
}

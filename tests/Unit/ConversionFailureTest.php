<?php

declare(strict_types=1);

use Alchemy\BinaryDriver\Exception\ExecutionFailureException;
use App\ValueObjects\ConversionFailure;
use FFMpeg\Exception\RuntimeException as FFMpegRuntimeException;
use ProtoneMedia\LaravelFFMpeg\Exporters\EncodingException;
use Tests\TestCase;

uses(TestCase::class);

it('turns yt-dlp errors into readable messages and keeps the raw error', function (string $error, string $message): void {
    $failure = ConversionFailure::fromDownloadError($error);

    expect($failure)
        ->message->toBe($message)
        ->details->toBe($error)
        ->expected->toBeTrue();
})->with([
    'youtube format' => ['[youtube] mu9pi84srZ8: Requested format is not available. Use --list-formats for a list of available formats', 'Für dieses Video wurde kein ladbares Format gefunden. Versuch es später noch einmal.'],
    'age restriction' => ['[youtube] uc0P2k7zIb4: Sorry, this content is age-restricted. This video is age-restricted and only available on YouTube', 'Das Video ist altersbeschränkt und kann nicht heruntergeladen werden.'],
    'age verification before 403' => ['[generic] 247a7c413e37e24c-h264-hd: Unable to download webpage: HTTP Error 403: age-verification-required (caused by <HTTPError 403: age-verification-required>)', 'Das Video ist altersbeschränkt und kann nicht heruntergeladen werden.'],
    'reddit login' => ['[Reddit] 1xx83kc: Account authentication is required. Use --cookies-from-browser or --cookies for the authentication.', 'Die Seite verlangt eine Anmeldung, das Video kann nicht heruntergeladen werden.'],
    'unsupported' => ['Unsupported URL: https://pr0.app/new/Gay/6986262', 'Diese Seite wird nicht unterstützt.'],
    'drm' => ['[DRM] The requested site is known to use DRM protection. It will NOT be supported.', 'Das Video ist kopiergeschützt (DRM) und kann nicht heruntergeladen werden.'],
    'instagram restricted' => ["[Instagram] Dgj_b8ZRD2a: This content isn't available to everyone: It can't be seen by certain audiences.", 'Das Video ist privat oder nicht mehr verfügbar.'],
    'twitter unavailable' => ['[twitter] 2131490552894132418: Video #1 is unavailable', 'Das Video ist privat oder nicht mehr verfügbar.'],
    'cloudflare' => ['[generic] Got HTTP Error 403 caused by Cloudflare anti-bot challenge', 'Die Seite blockiert den Download.'],
    'extractor broken' => ['[TikTok] 7712175651284847905: Unexpected response from webpage request; please report this issue on  https://github.com/yt-dlp/yt-dlp/issues?q= ', 'Die Seite hat unerwartet geantwortet und kann gerade nicht gelesen werden.'],
    'empty file' => ['The downloaded file is empty', 'Die heruntergeladene Datei ist leer.'],
    'no video in post' => ['[Instagram] DgerFgRoZ3c: There is no video in this post', 'In diesem Beitrag ist kein Video.'],
    'unknown' => ['[generic] something nobody has seen before', ConversionFailure::GENERIC_DOWNLOAD_MESSAGE],
]);

function encodingException(string $errorOutput): EncodingException
{
    $alchemy = new ExecutionFailureException('ffmpeg', "'/usr/bin/ffmpeg' '-i' '/home/app/storage/clip.mp4'", $errorOutput);

    return EncodingException::decorate(new FFMpegRuntimeException('Encoding failed', 0, $alchemy));
}

it('finds the cause of an encoding failure in the FFmpeg output', function (): void {
    $output = "ffmpeg version 6.1.1\n  configuration: --prefix=/usr\nInput #0, mov,mp4\nframe=  120 fps= 30 q=28.0 size=     256kB\n[mov,mp4 @ 0x1] moov atom not found\n/home/app/storage/clip.mp4: Invalid data found when processing input";

    $failure = ConversionFailure::fromEncodingException(encodingException($output));

    expect($failure->message)->toBe('Die Datei ist beschädigt oder kein gültiges Video.')
        ->and($failure->expected)->toBeTrue()
        ->and($failure->details)->toContain('moov atom not found')
        ->and($failure->details)->not->toContain('frame=  120');
});

it('treats a full disk as an application error', function (): void {
    $failure = ConversionFailure::fromEncodingException(encodingException('av_interleaved_write_frame(): No space left on device'));

    expect($failure->message)->toBe('Auf dem Server ist gerade kein Speicherplatz frei. Versuch es später noch einmal.')
        ->and($failure->expected)->toBeFalse();
});

it('falls back to the generic message and keeps the exception in the details', function (): void {
    $failure = ConversionFailure::fromEncodingException(new RuntimeException('Something broke'));

    expect($failure)
        ->message->toBe(ConversionFailure::GENERIC_ENCODING_MESSAGE)
        ->expected->toBeFalse()
        ->details->toBe('RuntimeException: Something broke');
});

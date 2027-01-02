<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Enums\EncodingMode;
use App\Models\Conversion;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/**
 * WebM, because the Chromium that Playwright installs cannot play H.264.
 */
function trimPreviewSample(): string
{
    $path = sys_get_temp_dir() . '/trim-preview-' . getmypid() . '.webm';

    (new Process([
        'ffmpeg', '-y', '-v', 'error',
        '-f', 'lavfi', '-i', 'testsrc=s=160x90:r=10:d=10',
        '-c:v', 'libvpx', '-g', '5', '-deadline', 'realtime', $path,
    ]))->mustRun();

    return $path;
}

it('fills in the trim times from the preview of a chosen file', function (): void {
    $page = visit(route('home'));

    $page->assertMissing('#trim-preview')
        ->click('Datei hochladen')
        ->attach('input[type=file]', trimPreviewSample())
        ->assertVisible('#trim-preview')
        ->assertSeeIn('#trim-selection', 'Länge 0:10');

    $page->script("document.querySelector('#trim-preview video').currentTime = 2.5");
    $page->click('Start hier')
        ->assertValue('#trimStart', '0:02,5');

    $page->script("document.querySelector('#trim-preview video').currentTime = 6");
    $page->click('Ende hier')
        ->assertValue('#trimEnd', '0:06')
        ->assertSeeIn('#trim-selection', 'Länge 0:03,5');

    // Audio-only keeps the trim and drops what only works on a picture.
    $page->click('#audio_only')
        ->assertVisible('#trim-preview')
        ->assertValue('#trimStart', '0:02,5')
        ->assertDontSee('Video-Segmente')
        ->assertDontSee('Wiedergabegeschwindigkeit');
});

it('follows trim times typed by hand and refuses an end before the start', function (): void {
    $page = visit(route('home'));

    $page->click('Datei hochladen')
        ->attach('input[type=file]', trimPreviewSample())
        ->assertSeeIn('#trim-selection', 'Länge 0:10')
        ->fill('#trimStart', '0:04')
        ->assertSeeIn('#trim-selection', 'Länge 0:06')
        ->fill('#trimEnd', '0:03')
        ->click('#startConversionButton')
        ->assertSee('Der Endzeitpunkt muss nach dem Startzeitpunkt liegen.')
        ->assertPathIs('/');
});

it('takes over the selection as a segment', function (): void {
    $page = visit(route('home'));

    $page->click('Datei hochladen')
        ->attach('input[type=file]', trimPreviewSample())
        ->assertSeeIn('#trim-selection', 'Länge 0:10')
        ->fill('#trimStart', '0:02,5')
        ->fill('#trimEnd', '0:06')
        ->click('Als Segment')
        ->assertSee('Segment 1')
        // Segments replace both times, the preview stays for the next one.
        ->assertMissing('#trimStart')
        ->assertMissing('#trimEnd')
        ->assertVisible('#trim-preview');

    expect($page->script("[...document.querySelectorAll('[id^=segment-] input, input[id^=segment-]')].map((input) => input.value)"))
        ->toBe(['2.5', '3.5']);
});

it('converts an upload with the chosen mode', function (): void {
    Storage::fake('conversions');
    $page = visit(route('home'));

    $page->click('Datei hochladen')
        ->attach('input[type=file]', trimPreviewSample())
        ->assertSeeIn('#encodingMode', 'Schnell')
        ->click('#encodingMode')
        ->click('Beste Qualität')
        ->assertSeeIn('#encodingMode', 'Beste Qualität')
        ->click('#startConversionButton')
        ->assertPathIs('/conversions');

    expect(Conversion::latest()->first())
        ->encoding_mode->toBe(EncodingMode::Best)
        ->status->toBe(ConversionStatus::FINISHED);
});

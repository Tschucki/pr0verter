<?php

declare(strict_types=1);

use App\Conversion\SegmentedSubtitles;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

it('moves subtitles along with the segments, also out of order', function (): void {
    $srt = "1\r\n00:00:01,000 --> 00:00:03,000\r\nEins\r\nzweite Zeile\r\n\r\n2\r\n00:01:00,500 --> 00:01:02,000\r\nZwei\r\n\r\n3\r\n00:05:00,000 --> 00:05:01,000\r\nWeg\r\n";

    expect(SegmentedSubtitles::retime($srt, [['start' => 60, 'duration' => 10], ['start' => 2, 'duration' => 4]]))->toBe(
        "1\n00:00:00,500 --> 00:00:02,000\nZwei\n\n2\n00:00:10,000 --> 00:00:11,000\nEins\nzweite Zeile\n"
    );
});

it('shortens the cues along with a faster video', function (): void {
    $srt = "1\n00:00:04,000 --> 00:00:05,000\nWelt\n";

    expect(trim(SegmentedSubtitles::retime($srt, [['start' => 3]], 2.0)))->toBe("1\n00:00:00,500 --> 00:00:01,000\nWelt");
});

it('reads the cues FFmpeg would read', function (string $srt): void {
    Storage::fake('conversions');
    Storage::disk('conversions')->put('clip.de.srt', $srt);
    Log::spy();

    $path = SegmentedSubtitles::write(Storage::disk('conversions')->path('clip.de.srt'), [['start' => 0]]);

    expect(trim(file_get_contents($path)))->toBe("1\n00:00:01,000 --> 00:00:02,000\nHallö");
    Log::shouldNotHaveReceived('warning');
})->with([
    'usual' => ["1\n00:00:01,000 --> 00:00:02,000\nHallö\n"],
    'short numbers' => ["1\n0:0:1.000 --> 0:0:2.000\nHallö\n"],
    'Windows line ends and byte order mark' => ["\xEF\xBB\xBF1\r\n00:00:01,000 --> 00:00:02,000\r\nHallö\r\n"],
    'UTF-16' => [fn (): string => "\xFF\xFE" . mb_convert_encoding("1\n00:00:01,000 --> 00:00:02,000\nHallö\n", 'UTF-16LE', 'UTF-8')],
]);

it('reports a file it cannot read', function (): void {
    Storage::fake('conversions');
    Storage::disk('conversions')->put('clip.srt', "WEBVTT\n\nHallo\n");
    Log::spy();

    $path = SegmentedSubtitles::write(Storage::disk('conversions')->path('clip.srt'), [['start' => 0]]);

    expect(file_get_contents($path))->toBe('');
    Log::shouldHaveReceived('warning')->once();
});

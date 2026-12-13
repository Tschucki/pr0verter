<?php

declare(strict_types=1);

use App\Conversion\Formats\H264Format;
use App\Conversion\MediaOperations\MaxSizeOperation;
use App\Enums\QualityTier;
use App\Enums\SpeedMode;
use App\Models\Conversion;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\FFProbe\DataMapping\Stream;
use FFMpeg\FFProbe\DataMapping\StreamCollection;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

uses(TestCase::class);

/**
 * @param  array<int, array<string, mixed>>  $streams
 * @param  array<string, mixed>  $format
 * @param  array<string, mixed>  $attributes
 */
function maxSizeVideoBitrate(int $maxSize, array $streams, array $format, array $attributes = []): int
{
    Storage::fake('conversions');

    $probe = Mockery::mock(FFProbe::class);
    $probe->shouldReceive('format')->andReturn(new Format($format));
    $probe->shouldReceive('streams')->andReturn(
        new StreamCollection(array_map(fn (array $stream): Stream => new Stream($stream), $streams))
    );
    app()->instance(FFProbe::class, $probe);

    $conversion = Mockery::mock(Conversion::class)->makePartial();
    $conversion->max_size = $maxSize;
    $conversion->audio = true;
    $conversion->audio_quality = 1.0;
    $conversion->trim_start = null;
    $conversion->trim_end = null;
    $conversion->file = (object) ['disk' => 'conversions', 'filename' => 'clip.mkv'];

    foreach ($attributes as $key => $value) {
        $conversion->{$key} = $value;
    }

    $result = (new MaxSizeOperation($conversion))->applyToFormat(new H264Format(QualityTier::FULL_HD));

    return $result->getKiloBitrate();
}

it('does not raise the bitrate of a small mkv that reports no stream bitrates', function (): void {
    // 50 MB in 263 s. Matroska has no per-stream bit_rate, only the overall one.
    $bitrate = maxSizeVideoBitrate(
        2000,
        [['codec_type' => 'video'], ['codec_type' => 'audio']],
        ['duration' => '263.0', 'bit_rate' => '1520000'],
    );

    // Overall bitrate minus the 192 kbit/s audio of the Full HD tier.
    expect($bitrate)->toBe(1328);
});

it('still shrinks a large mkv down to the size limit', function (): void {
    $bitrate = maxSizeVideoBitrate(
        50,
        [['codec_type' => 'video'], ['codec_type' => 'audio']],
        ['duration' => '100.0', 'bit_rate' => '20000000'],
    );

    // 48.5 MB usable * 8192 / 100 s = 3973 kbit/s, minus 192 kbit/s audio.
    expect($bitrate)->toBe(3781);
});

it('keeps using the stream bitrate when the container reports one', function (): void {
    $bitrate = maxSizeVideoBitrate(
        2000,
        [['codec_type' => 'video', 'bit_rate' => '1400000'], ['codec_type' => 'audio', 'bit_rate' => '128000']],
        ['duration' => '263.0', 'bit_rate' => '1530000'],
    );

    expect($bitrate)->toBe(1400);
});

it('falls back to the quality tier limit when no bitrate is known at all', function (): void {
    $bitrate = maxSizeVideoBitrate(
        2000,
        [['codec_type' => 'video']],
        ['duration' => '10.0'],
    );

    expect($bitrate)->toBe(QualityTier::FULL_HD->getH264MaxBitrate());
});

it('lowers the bitrate for a slowed-down video that runs longer', function (): void {
    $bitrate = maxSizeVideoBitrate(
        50,
        [['codec_type' => 'video'], ['codec_type' => 'audio']],
        ['duration' => '100.0', 'bit_rate' => '20000000'],
        ['speed_mode' => SpeedMode::Manual, 'playback_speed' => 0.5],
    );

    // At half speed the output runs 200 s: 48.5 MB * 8192 / 200 s = 1987 kbit/s, minus 192 kbit/s audio.
    expect($bitrate)->toBe(1795);
});

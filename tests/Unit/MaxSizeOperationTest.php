<?php

declare(strict_types=1);

use App\Conversion\Formats\H264Format;
use App\Conversion\MediaOperations\MaxSizeOperation;
use App\Enums\EncodingMode;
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
function maxSizeFormat(?int $maxSize, array $streams, array $format, array $attributes = [], EncodingMode $mode = EncodingMode::Fast): H264Format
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

    return (new MaxSizeOperation($conversion))->applyToFormat(new H264Format(QualityTier::FULL_HD, $mode));
}

/**
 * @param  array<int, array<string, mixed>>  $streams
 * @param  array<string, mixed>  $format
 * @param  array<string, mixed>  $attributes
 */
function maxSizeVideoBitrate(int $maxSize, array $streams, array $format, array $attributes = []): int
{
    return maxSizeFormat($maxSize, $streams, $format, $attributes)->getKiloBitrate();
}

it('does not raise the bitrate of a small mkv that reports no stream bitrates', function (): void {
    // 50 MB in 263 s. Matroska has no per-stream bit_rate, only the overall one.
    $bitrate = maxSizeVideoBitrate(
        80,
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
        80,
        [['codec_type' => 'video', 'bit_rate' => '1400000'], ['codec_type' => 'audio', 'bit_rate' => '128000']],
        ['duration' => '263.0', 'bit_rate' => '1530000'],
    );

    expect($bitrate)->toBe(1400);
});

/**
 * @return array{crf: int, maxrate: int, bufsize: int}
 */
function constantQualityOf(H264Format $format): array
{
    $parameters = $format->getAdditionalParameters();
    $value = fn (string $option): int => (int) $parameters[array_search($option, $parameters, true) + 1];

    expect($format->getPasses())->toBe(1);

    return ['crf' => $value('-crf'), 'maxrate' => $value('-maxrate'), 'bufsize' => $value('-bufsize')];
}

it('encodes once with constant quality when the size limit does not matter', function (?int $maxSize, string $duration, EncodingMode $mode, int $crf, int $maxrate): void {
    $quality = constantQualityOf(maxSizeFormat($maxSize, [['codec_type' => 'video']], ['duration' => $duration], mode: $mode));

    expect($quality['crf'])->toBe($crf)->and($quality['maxrate'])->toBe($maxrate);
})->with([
    'fast' => [2000, '98.0', EncodingMode::Fast, 18, 12000],
    'best' => [2000, '98.0', EncodingMode::Best, 14, 24000],
    'no limit at all' => [null, '98.0', EncodingMode::Fast, 18, 12000],
    'very short' => [2000, '2.0', EncodingMode::Fast, 18, 12000],
]);

it('takes more care of sources with a high bitrate', function (string $bitrate, string $preset, int $crf): void {
    $format = maxSizeFormat(2000, [['codec_type' => 'video', 'bit_rate' => $bitrate]], ['duration' => '98.0']);

    expect($format->getExtraParams())->toContain($preset)
        ->and(constantQualityOf($format)['crf'])->toBe($crf);
})->with([
    'web video' => ['2700000', 'veryfast', 18],
    'camera or 4K' => ['12000000', 'faster', 14],
]);

it('leaves room for the buffer when constant quality gets close to the limit', function (): void {
    // 48.5 MB usable * 8192 / 30 s = 13243 kbit/s.
    $quality = constantQualityOf(maxSizeFormat(50, [['codec_type' => 'video']], ['duration' => '30.0']));

    expect($quality['maxrate'] * 30 + $quality['bufsize'])->toBeLessThanOrEqual((int) (48.5 * 8192));
});

it('encodes long videos once as long as the limit leaves twice the source bitrate', function (): void {
    $streams = [['codec_type' => 'video', 'bit_rate' => '2500000']];

    // 45 minutes: 1940 MB * 8192 / 2700 s = 5886 kbit/s.
    expect(maxSizeFormat(2000, $streams, ['duration' => '2700.0'])->getPasses())->toBe(1)
        ->and(maxSizeFormat(2000, $streams, ['duration' => '3600.0'])->getPasses())->toBe(2)
        ->and(maxSizeFormat(2000, $streams, ['duration' => '2700.0'], mode: EncodingMode::Best)->getPasses())->toBe(2)
        // 13 minutes: two passes would fill the 2000 MB for no visible gain.
        ->and(maxSizeFormat(2000, $streams, ['duration' => '780.0'], mode: EncodingMode::Best)->getPasses())->toBe(1);
});

it('allows constant quality more than the bitrate of the source', function (): void {
    $format = maxSizeFormat(2000, [['codec_type' => 'video', 'bit_rate' => '15000000']], ['duration' => '98.0']);

    expect(constantQualityOf($format)['maxrate'])->toBe(30000);
});

it('encodes long videos faster so that the job ends in time', function (int $minutes, string $preset): void {
    $format = maxSizeFormat(
        2000,
        [['codec_type' => 'video', 'bit_rate' => '2500000']],
        ['duration' => (string) ($minutes * 60)],
        ['metadata' => ['width' => 1920, 'height' => 1080, 'framerate' => 30.0, 'duration' => $minutes * 60]],
        EncodingMode::Best,
    );

    expect($format->getExtraParams())->toContain($preset);
})->with([
    [5, 'slow'],
    [20, 'medium'],
    'two passes' => [60, 'medium'],
]);

it('uses the whole size limit for the best quality', function (): void {
    $streams = [['codec_type' => 'video', 'bit_rate' => '1400000']];

    // 77.6 MB usable * 8192 / 263 s, although the source has less.
    expect(maxSizeFormat(80, $streams, ['duration' => '263.0'], mode: EncodingMode::Best)->getKiloBitrate())->toBe(2417)
        ->and(maxSizeFormat(80, $streams, ['duration' => '263.0'])->getKiloBitrate())->toBe(1400);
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

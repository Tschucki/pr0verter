<?php

declare(strict_types=1);

use App\Conversion\MediaOperations\MultiSegmentTrimOperation;
use App\Conversion\StreamCopy;
use App\Enums\ConversionStatus;
use App\Enums\EncodingMode;
use App\Enums\SpeedMode;
use App\Enums\SubtitleMode;
use App\Jobs\ConversionJob;
use App\Models\Conversion;
use App\Models\File;
use App\Services\MediaGuard;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Process;

/*
 * Runs the real FFmpeg and looks at the file the user gets. Checking only the
 * arguments let broken commands through before.
 */

beforeEach(function (): void {
    // TestCase lets every file through; these tests use the real guard.
    $this->app->instance(MediaGuard::class, new MediaGuard);
    Event::fake();
    Storage::fake('conversions');
    Session::start();
});

/**
 * @param  list<string>  $output  Encoder arguments for the sample.
 */
function makeOutputSample(string $filename, array $output = [], string $size = '640x360', int $rate = 30, int $duration = 6): void
{
    $process = new Process([
        'ffmpeg', '-y', '-v', 'error',
        '-f', 'lavfi', '-i', "testsrc=s={$size}:r={$rate}:d={$duration}",
        '-f', 'lavfi', '-i', "sine=frequency=440:duration={$duration}:sample_rate=44100",
        ...($output ?: ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac']),
        '-metadata', 'title=Geheimer Ort',
        '-shortest', Storage::disk('conversions')->path($filename),
    ]);
    $process->mustRun();
}

/**
 * @param  array<string, mixed>  $settings
 */
function convertSample(string $filename, array $settings = []): Conversion
{
    $file = File::factory()->create([
        'session_id' => Session::getId(),
        'filename' => $filename,
        'extension' => pathinfo($filename, PATHINFO_EXTENSION),
        'size' => Storage::disk('conversions')->size($filename),
    ]);

    $conversion = Conversion::factory()->create([
        'session_id' => Session::getId(),
        'file_id' => $file->id,
        'status' => ConversionStatus::PENDING,
        'audio_quality' => 1.0,
        'max_size' => 2000,
        ...$settings,
    ]);

    ConversionJob::dispatchSync($conversion->id);

    return $conversion->fresh(['file']);
}

/**
 * @return array{format: array<string, mixed>, streams: array<string, array<string, mixed>>}
 */
function probeOutput(Conversion $conversion): array
{
    $process = new Process([
        'ffprobe', '-v', 'error', '-show_format', '-show_streams', '-of', 'json',
        Storage::disk('conversions')->path($conversion->file->filename),
    ]);
    $process->mustRun();
    $result = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);

    return [
        'format' => $result['format'],
        'streams' => collect($result['streams'])->keyBy('codec_type')->all(),
    ];
}

/**
 * Identical for a copied stream, different once it was encoded again.
 */
function videoStreamHash(string $filename): string
{
    $process = new Process([
        'ffmpeg', '-v', 'error', '-i', Storage::disk('conversions')->path($filename),
        '-map', '0:v:0', '-c', 'copy', '-f', 'md5', '-',
    ]);
    $process->mustRun();

    return trim($process->getOutput());
}

function storeSubtitles(string $path = 'subs/clip.en.srt'): string
{
    Storage::disk('conversions')->put($path, "1\n00:00:01,000 --> 00:00:02,000\nHallo\n\n2\n00:00:04,000 --> 00:00:05,000\nWelt\n");

    return $path;
}

it('embeds soft subtitles as a switchable track', function (array $settings, float $duration): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', [
        'subtitle_mode' => SubtitleMode::Soft,
        'subtitle_path' => storeSubtitles(),
        ...$settings,
    ]);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED);

    $output = probeOutput($conversion);

    expect($output['streams'])->toHaveKeys(['video', 'audio', 'subtitle'])
        ->and($output['streams']['subtitle']['codec_name'])->toBe('mov_text')
        ->and($output['streams']['subtitle']['tags']['language'])->toBe('eng')
        ->and((float) $output['streams']['video']['duration'])->toEqualWithDelta($duration, 0.15);
})->with([
    'whole video' => [[], 6.0],
    'trimmed' => [['trim_start' => 1, 'trim_end' => 5], 4.0],
    'twice as fast' => [['speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0], 3.0],
    'lower audio quality' => [['audio_quality' => 0.5], 6.0],
]);

it('keeps the size limit when soft subtitles are embedded', function (): void {
    // Noise does not compress, so only the limit keeps the file small.
    (new Process([
        'ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'nullsrc=s=640x360:r=30:d=8,geq=random(1)*255:128:128',
        '-c:v', 'libx264', '-preset', 'ultrafast', '-b:v', '20M', '-pix_fmt', 'yuv420p',
        Storage::disk('conversions')->path('noise.mp4'),
    ]))->mustRun();

    $conversion = convertSample('noise.mp4', [
        'subtitle_mode' => SubtitleMode::Soft,
        'subtitle_path' => storeSubtitles(),
        'max_size' => 3,
    ]);

    // The bitrate the limit allows is about 2900k; the lost one was 1000k.
    expect($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and($conversion->file->size)->toBeLessThan(3.3 * 1024 * 1024)
        ->and($conversion->file->size)->toBeGreaterThan(1.8 * 1024 * 1024);
});

it('copies a video that already fits instead of encoding it again', function (): void {
    makeOutputSample('clip.mp4');
    $before = videoStreamHash('clip.mp4');

    $conversion = convertSample('clip.mp4');
    $output = probeOutput($conversion);

    expect($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and($conversion->downloadable)->toBeTrue()
        ->and(videoStreamHash($conversion->file->filename))->toBe($before)
        ->and($output['streams'])->toHaveKeys(['video', 'audio'])
        ->and($output['format']['tags'] ?? [])->not->toHaveKey('title')
        ->and(Storage::disk('conversions')->exists('clip.mp4'))->toBeFalse();
});

it('only drops the sound when nothing else has to change', function (): void {
    makeOutputSample('clip.mov');
    $before = videoStreamHash('clip.mov');

    $conversion = convertSample('clip.mov', ['audio' => false]);

    expect($conversion->file->filename)->toBe('clip.mp4')
        ->and(videoStreamHash('clip.mp4'))->toBe($before)
        ->and(probeOutput($conversion)['streams'])->not->toHaveKey('audio');
});

it('still encodes what does not fit', function (array $sample, array $settings): void {
    makeOutputSample(...['filename' => 'clip.mp4', ...$sample]);
    $before = videoStreamHash('clip.mp4');

    $conversion = convertSample('clip.mp4', $settings);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and(videoStreamHash($conversion->file->filename))->not->toBe($before)
        ->and(probeOutput($conversion)['streams']['video']['codec_name'])->toBe('h264')
        ->and(probeOutput($conversion)['streams']['video']['pix_fmt'])->toBe('yuv420p');
})->with([
    'other codec' => [['output' => ['-c:v', 'libx265', '-preset', 'ultrafast', '-x265-params', 'log-level=error', '-c:a', 'aac']], []],
    '10 bit' => [['output' => ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p10le', '-c:a', 'aac']], []],
    'wider than full hd' => [['size' => '2000x200', 'duration' => 1], []],
    'full color range' => [['output' => ['-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuvj420p', '-c:a', 'aac']], []],
    'too few frames' => [['rate' => 15], []],
    'trim' => [[], ['trim_start' => 1]],
    'speed' => [[], ['speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0]],
    'audio quality' => [[], ['audio_quality' => 0.5]],
    'watermark' => [[], ['watermark' => true]],
]);

/**
 * Like a phone held upright: stored as landscape plus a rotation hint.
 */
function rotateSample(string $filename): void
{
    $disk = Storage::disk('conversions');
    $disk->move($filename, 'upright-' . $filename);

    (new Process([
        'ffmpeg', '-y', '-v', 'error', '-display_rotation', '90', '-i', $disk->path('upright-' . $filename),
        '-c', 'copy', $disk->path($filename),
    ]))->mustRun();
}

it('turns phone videos upright without shrinking them', function (array $settings): void {
    makeOutputSample('clip.mp4', size: '1920x1080', duration: 4);
    rotateSample('clip.mp4');

    $conversion = convertSample('clip.mp4', $settings);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED);

    $video = probeOutput($conversion)['streams']['video'];

    expect($video['side_data_list'] ?? [])->toBe([])
        ->and($video['width'])->toBe(1080)
        ->and($video['height'])->toBe(1920);
})->with([
    'whole video' => [[]],
    'segments' => [['segments' => [['start' => 1, 'duration' => 1], ['start' => 3, 'duration' => 1]]]],
    'watermark' => [['watermark' => true]],
]);

it('encodes when copying the streams fails', function (): void {
    makeOutputSample('clip.mp4');
    $this->mock(StreamCopy::class)
        ->shouldReceive('copyToMp4')->once()->andThrow(new RuntimeException('broken stream'));

    $conversion = convertSample('clip.mp4');

    expect($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and(probeOutput($conversion)['streams'])->toHaveKeys(['video', 'audio']);
});

it('trims an audio-only export', function (string $filename, array $encoder, array $trim, float $expected): void {
    makeOutputSample($filename, $encoder);

    $conversion = convertSample($filename, ['audio_only' => true, ...$trim]);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and($conversion->file->extension)->toBe('mp3');

    $output = probeOutput($conversion);

    expect($output['streams'])->not->toHaveKey('video')
        ->and($output['streams']['audio']['codec_name'])->toBe('mp3')
        ->and((float) $output['format']['duration'])->toEqualWithDelta($expected, 0.12);
})->with([
    'uploaded video' => ['clip.mp4', []],
    // yt-dlp already delivers an MP3 for links.
    'linked video' => ['clip.mp3', ['-map', '1:a', '-c:a', 'libmp3lame', '-q:a', '0']],
])->with([
    'start and end' => [['trim_start' => 1.5, 'trim_end' => 4], 2.5],
    'only start' => [['trim_start' => 2], 4.0],
    'only end' => [['trim_end' => 3.5], 3.5],
    'end after the source' => [['trim_start' => 4, 'trim_end' => 60], 2.0],
]);

it('cuts video on tenths of a second', function (): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', ['trim_start' => 1.5, 'trim_end' => 3.2]);

    expect((float) probeOutput($conversion)['streams']['video']['duration'])->toEqualWithDelta(1.7, 0.05);
});

it('explains a trim that starts after the video ends', function (bool $audioOnly): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', ['trim_start' => 90, 'audio_only' => $audioOnly]);

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->error_message)->toBe('Der gewählte Ausschnitt liegt außerhalb des Videos.');
})->with([true, false]);

it('joins segments', function (array $settings, float $duration, array $sample = []): void {
    makeOutputSample(...['filename' => 'clip.mp4', ...$sample]);

    $hasSubtitles = isset($settings['subtitle_mode']);
    $conversion = convertSample('clip.mp4', [
        'segments' => [['start' => 0.5, 'duration' => 1], ['start' => 3, 'duration' => 1.5]],
        ...($hasSubtitles ? ['subtitle_path' => storeSubtitles()] : []),
        ...$settings,
    ]);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and((float) probeOutput($conversion)['format']['duration'])->toEqualWithDelta($duration, 0.15);
})->with([
    'plain' => [[], 2.5],
    'without sound' => [['audio' => false], 2.5],
    'source without sound' => [[], 2.5, ['output' => ['-an', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p']]],
    // Black bars around the picture, so there is something to crop.
    'auto crop' => [['auto_crop' => true], 2.5, ['size' => '640x240', 'output' => ['-vf', 'pad=640:360:0:60', '-c:v', 'libx264', '-preset', 'ultrafast', '-pix_fmt', 'yuv420p', '-c:a', 'aac']]],
    'watermark' => [['watermark' => true], 2.5],
    'audio quality' => [['audio_quality' => 0.5], 2.5],
    'speed' => [['speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0], 1.25],
    'soft subtitles' => [['subtitle_mode' => SubtitleMode::Soft], 2.5],
    'all at once' => [[
        'auto_crop' => true, 'watermark' => true, 'interpolation' => true, 'max_size' => 20,
        'subtitle_mode' => SubtitleMode::Burn, 'speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0,
    ], 1.25],
    'burned subtitles' => [['subtitle_mode' => SubtitleMode::Burn], 2.5],
    'interpolation' => [['interpolation' => true], 2.5],
    'above 1080p' => [['max_size' => 50], 2.5, ['size' => '2560x1440']],
    '60 fps' => [[], 2.5, ['rate' => 60]],
    'end after the source' => [['segments' => [['start' => 5, 'duration' => 30]]], 1.0],
    'start after the source' => [['segments' => [['start' => 0, 'duration' => 1], ['start' => 20, 'duration' => 2]]], 1.0],
]);

it('keeps the frame rate, the sound and the subtitles of segments', function (): void {
    makeOutputSample('clip.mp4', rate: 50);

    $conversion = convertSample('clip.mp4', [
        'segments' => [['start' => 4, 'duration' => 1], ['start' => 0.5, 'duration' => 2]],
        'subtitle_mode' => SubtitleMode::Soft,
        'subtitle_path' => storeSubtitles(),
    ]);
    $output = probeOutput($conversion);

    expect($output['streams'])->toHaveKeys(['video', 'audio', 'subtitle'])
        ->and($output['streams']['video']['index'])->toBe(0)
        ->and($output['streams']['video']['r_frame_rate'])->toBe('50/1');
});

it('fails clearly when no segment is inside the video', function (): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', ['segments' => [['start' => 90, 'duration' => 5]]]);

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->error_message)->toBe('Der gewählte Ausschnitt liegt außerhalb des Videos.');
});

/**
 * Average brightness of the first picture, 0 (black) to 255.
 */
function firstPictureBrightness(Conversion $conversion): int
{
    $process = new Process([
        'ffmpeg', '-v', 'error', '-i', Storage::disk('conversions')->path($conversion->file->filename),
        '-frames:v', '1', '-vf', 'scale=1:1,format=gray', '-f', 'rawvideo', '-',
    ]);
    $process->mustRun();

    return ord($process->getOutput()[0]);
}

/**
 * Gets brighter by 20 steps per second, with a single keyframe at the start.
 */
function makeBrighteningSample(string $filename, float $audioSeconds = 8): void
{
    $isWebm = str_ends_with($filename, '.webm');

    $process = new Process([
        'ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'color=black:s=320x180:r=30:d=8,format=gray,geq=lum=20*T+20,format=yuv420p',
        '-f', 'lavfi', '-i', "sine=duration={$audioSeconds}", '-g', '999',
        ...($isWebm
            // Written to a pipe like a browser recording: no length, no index.
            ? ['-c:v', 'libvpx', '-deadline', 'realtime', '-c:a', 'libvorbis', '-f', 'webm', '-']
            : ['-c:v', 'libx264', '-c:a', 'aac', Storage::disk('conversions')->path($filename)]),
    ]);
    $process->mustRun();

    if ($isWebm) {
        Storage::disk('conversions')->put($filename, $process->getOutput());
    }
}

it('starts a trimmed video at the chosen moment', function (array $settings, float $duration, string $filename = 'clip.mp4'): void {
    makeBrighteningSample($filename);

    $conversion = convertSample($filename, ['trim_start' => 5, ...$settings]);

    expect($conversion->error_details)->toBeNull()
        ->and(firstPictureBrightness($conversion))->toEqualWithDelta(120, 6);

    $streams = probeOutput($conversion)['streams'];

    expect((float) $streams['video']['duration'])->toEqualWithDelta($duration, 0.15)
        ->and((float) $streams['audio']['duration'])->toEqualWithDelta($duration, 0.15);
})->with([
    'with an end' => [['trim_end' => 7], 2.0],
    'up to the end' => [[], 3.0],
    'twice as fast' => [['trim_end' => 7, 'speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0], 1.0],
    'best quality' => [['trim_end' => 7, 'encoding_mode' => EncodingMode::Best], 2.0],
    // FFmpeg cannot jump in these and lost the whole picture.
    'MPEG-TS' => [['trim_end' => 7], 2.0, 'clip.ts'],
    'AVI' => [['trim_end' => 7], 2.0, 'clip.avi'],
    'browser recording' => [['trim_end' => 7], 2.0, 'clip.webm'],
    'browser recording up to the end' => [[], 3.0, 'clip.webm'],
]);

it('plays segments in the chosen order with their own sound', function (string $filename): void {
    // The sound ends after three seconds, so the first part is silent.
    makeBrighteningSample($filename, audioSeconds: 3);

    $conversion = convertSample($filename, [
        'segments' => [['start' => 5, 'duration' => 1], ['start' => 20, 'duration' => 2], ['start' => 0, 'duration' => 2], ['start' => 2, 'duration' => 1]],
    ]);

    expect($conversion->error_details)->toBeNull();

    $path = Storage::disk('conversions')->path($conversion->file->filename);
    $brightness = function (string $second) use ($path): int {
        $process = new Process(['ffmpeg', '-v', 'error', '-ss', $second, '-i', $path, '-frames:v', '1', '-vf', 'scale=1:1,format=gray', '-f', 'rawvideo', '-']);
        $process->mustRun();

        return ord($process->getOutput()[0]);
    };
    $loudness = function (string $second) use ($path): int {
        $process = new Process(['ffmpeg', '-v', 'error', '-ss', $second, '-t', '0.5', '-i', $path, '-map', '0:a:0', '-f', 's16le', '-ac', '1', '-']);
        $process->mustRun();

        return max(array_map(abs(...), unpack('s*', $process->getOutput())));
    };

    // Seconds 5.5, 1 and 2.5 of the source.
    expect($brightness('0.5'))->toEqualWithDelta(133, 6)
        ->and($brightness('2'))->toEqualWithDelta(28, 6)
        ->and($brightness('3.5'))->toEqualWithDelta(63, 6)
        ->and($loudness('0.2'))->toBeLessThan(100)
        ->and($loudness('1.5'))->toBeGreaterThan(1000)
        ->and($loudness('3.2'))->toBeGreaterThan(1000)
        ->and((float) probeOutput($conversion)['format']['duration'])->toEqualWithDelta(4.0, 0.15);
})->with(['clip.mp4', 'clip.ts']);

it('reads the source once unless a segment goes back in time', function (array $segments, int $inputs, bool $seekable): void {
    $conversion = new Conversion([
        'segments' => $segments,
        'metadata' => ['duration' => 60.0, 'seekable' => $seekable],
    ]);

    $arguments = MultiSegmentTrimOperation::inputArguments($conversion, '/source.mp4', ['-format_whitelist', 'mp4']);
    $counts = array_count_values($arguments);

    // PHP-FFMpeg adds the last "-i" itself.
    expect($counts['-i'] ?? 0)->toBe($inputs - 1)
        ->and($counts['-format_whitelist'])->toBe($inputs)
        ->and(in_array('-ss', $arguments, true))->toBe($seekable);
})->with([
    'in order' => [[['start' => 5, 'duration' => 2], ['start' => 10, 'duration' => 2], ['start' => 30]], 1],
    'going back' => [[['start' => 30, 'duration' => 2], ['start' => 10, 'duration' => 2], ['start' => 12, 'duration' => 2]], 2],
    'the same part twice' => [[['start' => 5, 'duration' => 2], ['start' => 5, 'duration' => 2]], 2],
])->with([true, false]);

it('turns a song into an MP3 although "audio only" is off', function (string $filename, array $settings, float $duration): void {
    $disk = Storage::disk('conversions');
    (new Process([
        'ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'sine=duration=6', '-f', 'lavfi', '-i', 'color=red:s=300x300:r=1:d=1',
        '-map', '0', '-map', '1', '-c:v', 'mjpeg', '-disposition:v', 'attached_pic', $disk->path($filename),
    ]))->mustRun();

    $conversion = convertSample($filename, $settings);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and($conversion->file->extension)->toBe('mp3')
        ->and((float) probeOutput($conversion)['format']['duration'])->toEqualWithDelta($duration, 0.15);
})->with([
    'MP3' => ['song.mp3', [], 6.0],
    'trimmed MP3' => ['song.mp3', ['trim_start' => 1, 'trim_end' => 3], 2.0],
    'M4A with a watermark' => ['song.m4a', ['watermark' => true], 6.0],
]);

it('explains settings that do not fit the source', function (string $filename, array $encoder, array $settings, string $message): void {
    makeOutputSample($filename, $encoder);

    $conversion = convertSample($filename, $settings);

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->error_message)->toBe($message);
})->with([
    'segments of a song' => ['clip.mp3', ['-vn'], ['segments' => [['start' => 1, 'duration' => 2]]], 'Die Datei enthält nur Ton. Segmente und Tempo gehen nur mit Videos, Start und Ende auch hier.'],
    'faster song' => ['clip.mp3', ['-vn'], ['speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0], 'Die Datei enthält nur Ton. Segmente und Tempo gehen nur mit Videos, Start und Ende auch hier.'],
    'sound of a silent video' => ['clip.mp4', ['-an', '-c:v', 'libx264', '-pix_fmt', 'yuv420p'], ['audio_only' => true], 'Das Video hat keinen Ton.'],
]);

it('converts with the lowest audio quality', function (array $settings): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', ['audio_quality' => 0.01, ...$settings]);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and(probeOutput($conversion)['streams'])->toHaveKey('audio');
})->with([
    'video' => [[]],
    'audio only' => [['audio_only' => true]],
]);

it('says so when nothing readable is left at the chosen position', function (): void {
    $disk = Storage::disk('conversions');
    // The picture ends after two of six seconds.
    (new Process([
        'ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc=s=320x180:r=30:d=2', '-f', 'lavfi', '-i', 'sine=duration=6',
        '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', $disk->path('clip.mp4'),
    ]))->mustRun();

    $conversion = convertSample('clip.mp4', ['trim_start' => 4, 'trim_end' => 5]);

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->error_message)->toBe('An dieser Stelle enthält die Datei kein Bild oder keinen Ton. Vielleicht ist sie beschädigt.')
        ->and($disk->files())->toBe(['clip.mp4']);
});

it('keeps soft subtitles in step with a trimmed video', function (array $settings, string $times): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', [
        'trim_start' => 3,
        'subtitle_mode' => SubtitleMode::Soft,
        'subtitle_path' => storeSubtitles(),
        ...$settings,
    ]);

    $process = new Process([
        'ffmpeg', '-v', 'error', '-i', Storage::disk('conversions')->path($conversion->file->filename), '-f', 'srt', '-',
    ]);
    $process->mustRun();

    // "Welt" is at second 4 of the source.
    expect($process->getOutput())->toContain($times)->toContain('Welt')->not->toContain('Hallo');
})->with([
    'same speed' => [[], '00:00:01,000 --> 00:00:02,000'],
    'twice as fast' => [['speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0], '00:00:00,500 --> 00:00:01,000'],
]);

it('converts a cut without any subtitle in it', function (SubtitleMode $mode, array $cut): void {
    makeOutputSample('clip.mp4');

    $conversion = convertSample('clip.mp4', [
        ...$cut,
        'subtitle_mode' => $mode,
        'subtitle_path' => storeSubtitles(),
    ]);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED);
})->with([
    'switchable' => SubtitleMode::Soft,
    'burned in' => SubtitleMode::Burn,
])->with([
    'trim' => [['trim_start' => 2.5, 'trim_end' => 3.5]],
    'segments' => [['segments' => [['start' => 2.5, 'duration' => 0.5], ['start' => 5.2, 'duration' => 0.5]]]],
]);

it('burns the right subtitle into a trimmed video', function (string $filename): void {
    (new Process([
        'ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'color=black:s=640x360:r=30:d=6',
        '-c:v', 'libx264', '-pix_fmt', 'yuv420p', Storage::disk('conversions')->path($filename),
    ]))->mustRun();

    // Only second 4 to 5 has a line, second 1 to 2 of the output.
    Storage::disk('conversions')->put('subs/late.en.srt', "1\n00:00:04,000 --> 00:00:05,000\nWWWWWWWWWWWWWWWWWW\n");

    $conversion = convertSample($filename, [
        'trim_start' => 3,
        'subtitle_mode' => SubtitleMode::Burn,
        'subtitle_path' => 'subs/late.en.srt',
    ]);

    $brightness = function (string $second) use ($conversion): int {
        $process = new Process([
            'ffmpeg', '-v', 'error', '-ss', $second, '-i', Storage::disk('conversions')->path($conversion->file->filename),
            '-frames:v', '1', '-f', 'rawvideo', '-pix_fmt', 'gray', '-',
        ]);
        $process->mustRun();

        return max(unpack('C*', $process->getOutput()));
    };

    expect($conversion->error_details)->toBeNull()
        ->and($brightness('0.5'))->toBeLessThan(60)
        ->and($brightness('1.5'))->toBeGreaterThan(200);
})->with(['clip.mp4', 'clip.ts']);

it('converts a part without any subtitle line', function (SubtitleMode $mode, string $filename): void {
    makeOutputSample($filename);
    Storage::disk('conversions')->put('subs/clip.de.srt', "1\n00:00:00,500 --> 00:00:01,000\nHallo\n");

    $conversion = convertSample($filename, ['trim_start' => 3, 'trim_end' => 5, 'subtitle_mode' => $mode, 'subtitle_path' => 'subs/clip.de.srt']);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and(probeOutput($conversion)['streams'])->toHaveKeys(['video', 'audio']);
})->with([SubtitleMode::Soft, SubtitleMode::Burn])->with(['clip.mp4', 'clip.ts']);

it('burns in nothing but real subtitles', function (): void {
    makeOutputSample('clip.mp4');
    Storage::disk('conversions')->put('subs/evil.en.srt', "#EXTM3U\n#EXTINF:1,\nfile:///etc/hostname\n");

    $conversion = convertSample('clip.mp4', ['subtitle_mode' => SubtitleMode::Burn, 'subtitle_path' => 'subs/evil.en.srt']);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED);
});

it('stays below the size limit in both modes', function (EncodingMode $mode, int $maxSize): void {
    (new Process([
        'ffmpeg', '-y', '-v', 'error', '-f', 'lavfi', '-i', 'testsrc2=s=1280x720:r=30:d=6,noise=alls=80:allf=t',
        '-c:v', 'mpeg4', '-b:v', '40M', Storage::disk('conversions')->path('noise.mkv'),
    ]))->mustRun();

    $conversion = convertSample('noise.mkv', ['max_size' => $maxSize, 'encoding_mode' => $mode]);

    expect($conversion->error_details)->toBeNull()
        ->and($conversion->status)->toBe(ConversionStatus::FINISHED)
        ->and(Storage::disk('conversions')->size($conversion->file->filename))->toBeLessThanOrEqual($maxSize * 1024 * 1024);
})->with([
    'fast, tight' => [EncodingMode::Fast, 3],
    'best, tight' => [EncodingMode::Best, 3],
    'fast, roomy' => [EncodingMode::Fast, 40],
    'best, roomy' => [EncodingMode::Best, 40],
]);

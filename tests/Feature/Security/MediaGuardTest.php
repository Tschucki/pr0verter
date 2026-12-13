<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Jobs\ConversionJob;
use App\Models\Conversion;
use App\Models\File;
use App\Services\MediaGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Storage;

/**
 * Writes a real media file with FFmpeg, or a crafted text file.
 */
function mediaFixture(string $name, ?array $ffmpegOutputArgs = null, ?string $content = null): string
{
    $dir = sys_get_temp_dir() . '/pr0verter-media-guard';
    @mkdir($dir, 0777, true);
    $path = $dir . '/' . $name;

    if ($content !== null) {
        file_put_contents($path, $content);

        return $path;
    }

    if (! is_file($path)) {
        Process::run([
            (string) config('laravel-ffmpeg.ffmpeg.binaries'), '-v', 'error', '-y',
            '-f', 'lavfi', '-i', 'testsrc=size=160x120:rate=10',
            '-f', 'lavfi', '-i', 'sine=frequency=440',
            '-t', '1', '-shortest',
            ...$ffmpegOutputArgs,
            $path,
        ])->throw();
    }

    return $path;
}

beforeEach(function (): void {
    // TestCase lets every file through; these tests use the real guard.
    $this->app->instance(MediaGuard::class, new MediaGuard);
});

it('accepts real video and audio files', function (string $name, array $args): void {
    expect(app(MediaGuard::class)->isAllowedMedia(mediaFixture($name, $args)))->toBeTrue();
})->with([
    'mp4' => ['ok.mp4', ['-c:v', 'libx264', '-c:a', 'aac']],
    'mkv' => ['ok.mkv', ['-c:v', 'libx264', '-c:a', 'aac']],
    'webm' => ['ok.webm', ['-c:v', 'libvpx', '-c:a', 'libvorbis']],
    'mov' => ['ok.mov', ['-c:v', 'libx264', '-c:a', 'aac']],
    'mp3' => ['ok.mp3', ['-vn', '-c:a', 'libmp3lame']],
    'wav' => ['ok.wav', ['-vn']],
]);

it('rejects files that make FFmpeg open other files or addresses', function (string $name, string $content): void {
    expect(app(MediaGuard::class)->isAllowedMedia(mediaFixture($name, content: $content)))->toBeFalse();
})->with([
    'hls playlist reading a local file' => ['evil.m3u8', "#EXTM3U\n#EXT-X-MEDIA-SEQUENCE:0\n#EXTINF:10.0,\nfile:///etc/passwd.ts\n#EXT-X-ENDLIST\n"],
    'hls playlist reaching an internal host' => ['evil2.m3u8', "#EXTM3U\n#EXTINF:10.0,\nhttp://127.0.0.1/secret.ts\n#EXT-X-ENDLIST\n"],
    'hls playlist disguised as mp4' => ['evil.mp4', "#EXTM3U\n#EXTINF:10.0,\nhttp://127.0.0.1/secret.ts\n#EXT-X-ENDLIST\n"],
    'concat list' => ['evil.ffconcat', "ffconcat version 1.0\nfile ok.mp4\n"],
    'sdp description' => ['evil.sdp', "v=0\no=- 0 0 IN IP4 127.0.0.1\ns=x\nc=IN IP4 127.0.0.1\nt=0 0\nm=video 5004 RTP/AVP 96\na=rtpmap:96 H264/90000\n"],
    'plain text' => ['notes.txt', 'just some text'],
    'html' => ['page.mp4', '<html><script>alert(1)</script></html>'],
]);

it('rejects a missing file', function (): void {
    expect(app(MediaGuard::class)->isAllowedMedia('/does/not/exist.mp4'))->toBeFalse();
});

it('restricts FFmpeg inputs to local files and the allowed demuxers', function (): void {
    $options = app(MediaGuard::class)->inputOptions();

    expect($options)->toContain('-protocol_whitelist', 'file', '-format_whitelist')
        ->and($options[array_search('-format_whitelist', $options, true) + 1])
        ->toContain('mov')
        ->not->toContain('hls')
        ->not->toContain('concat');
});

it('rejects an uploaded playlist before anything is stored', function (): void {
    $this->withoutVite();
    Storage::fake('conversions');
    Bus::fake([ConversionJob::class]);
    Event::fake();

    $playlist = mediaFixture('upload.m3u8', content: "#EXTM3U\n#EXTINF:10.0,\nhttp://127.0.0.1/secret.ts\n#EXT-X-ENDLIST\n");

    $this->from(route('home'))->post(route('converter.start'), [
        'file' => new UploadedFile($playlist, 'clip.mp4', 'video/mp4', null, true),
        'audio' => true,
        'audioQuality' => 1.0,
    ])->assertSessionHasErrors('file');

    expect(File::count())->toBe(0)->and(Conversion::count())->toBe(0);
    Bus::assertNotDispatched(ConversionJob::class);
});

it('accepts an uploaded video', function (): void {
    $this->withoutVite();
    Storage::fake('conversions');
    Bus::fake([ConversionJob::class]);
    Event::fake();

    $video = mediaFixture('upload.mp4', ['-c:v', 'libx264', '-c:a', 'aac']);

    $this->from(route('home'))->post(route('converter.start'), [
        'file' => new UploadedFile($video, 'clip.mp4', 'video/mp4', null, true),
        'audio' => true,
        'audioQuality' => 1.0,
    ])->assertSessionHasNoErrors();

    Bus::assertDispatched(ConversionJob::class);
});

it('rejects uploads above the size limit', function (): void {
    $this->withoutVite();
    config(['converter.upload.max_size_mb' => 1]);

    $this->from(route('home'))->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('big.mp4', 2048, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
    ])->assertSessionHasErrors('file');
});

it('fails a conversion whose source is no media file, also for raw downloads', function (bool $raw): void {
    Storage::fake('conversions');
    Storage::disk('conversions')->put('internal.unknown_video', "#EXTM3U\n#EXTINF:10.0,\nhttp://127.0.0.1/secret.ts\n");

    $conversion = Conversion::factory()->create([
        'status' => ConversionStatus::PENDING,
        'raw_download' => $raw,
        'audio_quality' => 1.0,
        'file_id' => fn () => File::factory()->create(['filename' => 'internal.unknown_video', 'disk' => 'conversions'])->id,
    ]);

    (new ConversionJob($conversion->id))->handle();

    $conversion->refresh();

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->downloadable)->toBeFalse()
        ->and($conversion->error_message)->toBe('Die Datei ist kein unterstütztes Video- oder Audioformat.');
})->with(['converted' => false, 'raw download' => true]);

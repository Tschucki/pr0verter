<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Enums\SubtitleMode;
use App\Events\ConversionFailed;
use App\Events\ConversionFinished;
use App\Events\ConversionProgressEvent;
use App\Events\DownloadProgress;
use App\Jobs\ConversionJob;
use App\Jobs\DownloadVideoJob;
use App\Models\Conversion;
use App\Services\Pr0verterYoutubeDl;
use App\Support\LiveBroadcastPause;
use App\Support\LiveProgress;
use Illuminate\Contracts\Broadcasting\Broadcaster;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Symfony\Component\Process\Process;
use YoutubeDl\Entity\Video;
use YoutubeDl\Entity\VideoCollection;
use YoutubeDl\Options;
use YoutubeDl\Process\ProcessBuilderInterface;

beforeEach(function (): void {
    app()->alias(Pr0verterYoutubeDl::class, 'pr0verter-yt-dlp');
    Storage::fake('conversions');
    LiveBroadcastPause::reset();
});

afterEach(function (): void {
    // The pause is per process and would swallow events in later tests.
    LiveBroadcastPause::reset();
});

it('names the phase yt-dlp is in', function (string $output, ?string $stage): void {
    expect(Pr0verterYoutubeDl::detectStage($output))->toBe($stage);
})->with([
    'page' => ['[youtube] mu9pi84srZ8: Downloading webpage', 'reading_page'],
    'url' => ['[generic] Extracting URL: https://example.com/clip', 'reading_page'],
    'download' => ['[download] Destination: /tmp/abc.f137.mp4', 'downloading'],
    'merge' => ['[Merger] Merging formats into "/tmp/abc.mp4"', 'merging'],
    'audio' => ['[ExtractAudio] Destination: /tmp/abc.mp3', 'extracting_audio'],
    'fixup' => ['[FixupM3u8] Fixing MPEG-TS in MP4 container of "/tmp/abc.mp4"', 'post_processing'],
    'last line wins' => ["[download] Destination: /tmp/a.mp4\n[download] 100% of 1.00MiB\n[Merger] Merging formats into \"/tmp/a.mp4\"", 'merging'],
    'progress only' => ['[download]  45.3% of 12.34MiB at 1.23MiB/s ETA 00:10', null],
    'thumbnail' => ['[info] Downloading video thumbnail 41 ...', null],
]);

it('announces a finished conversion once, not again on later updates', function (): void {
    Event::fake([ConversionFinished::class, ConversionFailed::class]);

    $conversion = Conversion::factory()->create(['status' => ConversionStatus::PROCESSING, 'audio_quality' => 1.0]);

    $conversion->update(['status' => ConversionStatus::FINISHED, 'downloadable' => true]);
    $conversion->update(['thumbnail_path' => 'thumbnails/later.jpg']);

    Event::assertDispatchedTimes(ConversionFinished::class, 1);
    Event::assertDispatched(ConversionFinished::class, fn (ConversionFinished $event): bool => $event->conversionId === $conversion->id);
    Event::assertNotDispatched(ConversionFailed::class);
});

it('announces a failure with the message meant for the user', function (): void {
    Event::fake([ConversionFinished::class, ConversionFailed::class]);

    $conversion = Conversion::factory()->create(['status' => ConversionStatus::PROCESSING, 'audio_quality' => 1.0]);

    $conversion->update([
        'status' => ConversionStatus::FAILED,
        'error_message' => 'Diese Seite wird nicht unterstützt.',
        'error_details' => '/home/secret/path',
    ]);

    Event::assertDispatched(ConversionFailed::class, fn (ConversionFailed $event): bool => $event->conversionId === $conversion->id
        && $event->message === 'Diese Seite wird nicht unterstützt.'
        && ! in_array('/home/secret/path', get_object_vars($event), true));
});

it('drops a live event when the broadcast fails instead of breaking the job', function (): void {
    Broadcast::extend('failing', fn () => new class implements Broadcaster
    {
        public function auth($request) {}

        public function validAuthenticationResponse($request, $result) {}

        public function broadcast(array $channels, $event, array $payload = [])
        {
            throw new RuntimeException('Reverb is down');
        }
    });
    config([
        'broadcasting.default' => 'failing',
        'broadcasting.connections.failing' => ['driver' => 'failing'],
    ]);
    Log::spy();

    $conversion = Conversion::factory()->create(['status' => ConversionStatus::PROCESSING, 'audio_quality' => 1.0]);

    expect(ConversionProgressEvent::dispatch($conversion->id, 42, 30, 1200.0))->toBeNull()
        ->and(LiveBroadcastPause::active())->toBeTrue();

    // Paused: the next event does not try again.
    expect(ConversionProgressEvent::dispatch($conversion->id, 43, 29, 1200.0))->toBeNull();

    Log::shouldHaveReceived('warning')->once()->withArgs(fn (string $message): bool => str_starts_with($message, 'Live broadcast failed'));
});

it('reports page reading, each media part and the merge while downloading', function (): void {
    Event::fake([DownloadProgress::class]);

    $conversion = Conversion::factory()->createQuietly([
        'file_id' => null,
        'url' => 'https://example.com/video',
        'status' => ConversionStatus::PENDING,
        'subtitle_mode' => SubtitleMode::None,
        'audio_quality' => 1.0,
    ]);

    $liveDuringDownload = null;

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use ($conversion, &$liveDuringDownload): void {
        $onProgress = null;
        $onStage = null;

        $mock->shouldReceive('onProgress')->andReturnUsing(function (callable $callback) use ($mock, &$onProgress) {
            $onProgress = $callback;

            return $mock;
        });
        $mock->shouldReceive('onStage')->andReturnUsing(function (callable $callback) use ($mock, &$onStage) {
            $onStage = $callback;

            return $mock;
        });
        $mock->shouldReceive('download')->once()->andReturnUsing(function () use (&$onProgress, &$onStage, $conversion, &$liveDuringDownload): VideoCollection {
            $onStage('reading_page');
            $onProgress('abc.de.vtt', '100%', '1.00KiB', '1.00MiB/s', '00:00');
            $onProgress('abc.f137.mp4', '100%', '10.00MiB', '2.00MiB/s', '00:00');
            $onStage('downloading');
            $onProgress('abc.f140.m4a', '100%', '1.00MiB', '2.00MiB/s', '00:00');
            $onStage('merging');

            $liveDuringDownload = $conversion->fresh()->toArray()['live_progress']['download'];

            return new VideoCollection([new Video(['error' => 'stop here'])]);
        });
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    $sent = [];
    Event::assertDispatched(DownloadProgress::class, function (DownloadProgress $event) use (&$sent): bool {
        $sent[] = [$event->stage, $event->part];

        return true;
    });

    expect($sent)->toBe([
        ['reading_page', null],
        ['downloading', 1],
        ['downloading', 2],
        ['merging', 2],
    ])
        ->and($liveDuringDownload)->toMatchArray(['stage' => 'merging', 'part' => 2, 'percentage' => '100%']);
});

it('only hands out the last progress of the step that is running', function (): void {
    $conversion = Conversion::factory()->createQuietly(['status' => ConversionStatus::PROCESSING, 'audio_quality' => 1.0]);

    LiveProgress::remember($conversion->id, LiveProgress::ENCODING, ['percentage' => 42]);
    LiveProgress::remember($conversion->id, LiveProgress::DOWNLOAD, ['percentage' => '100%']);

    expect($conversion->toArray()['live_progress'])->toBe([
        'download' => null,
        'encoding' => ['percentage' => 42],
    ]);

    $conversion->update(['status' => ConversionStatus::FINISHED]);

    expect(LiveProgress::get($conversion->id, LiveProgress::ENCODING))->toBeNull();
});

it('estimates the time left from the recent encoding speed', function (): void {
    // Pass one ran at 10 %/s, pass two runs at 2 %/s.
    $samples = [[0.0, 10], [1.0, 20], [2.0, 30], [3.0, 40], [4.0, 50], [5.0, 52], [6.0, 54], [7.0, 56]];

    $recent = array_slice($samples, 4);
    expect(ConversionJob::estimateRemainingSeconds($recent, 7.0))->toBe(22);

    // Old samples drop out of the window.
    $all = $samples;
    ConversionJob::estimateRemainingSeconds($all, 20.0, 15.0);
    expect($all)->toHaveCount(3);

    $tooShort = [[0.0, 10], [1.0, 20]];
    expect(ConversionJob::estimateRemainingSeconds($tooShort, 1.0))->toBeNull();
});

it('keeps target, progress and phase in order when yt-dlp prints them in one block', function (): void {
    // Output of a YouTube download with separate video and audio plus
    // subtitles, arriving as a single buffer (the worst case).
    $transcript = implode("\n", [
        '[youtube] Extracting URL: https://www.youtube.com/watch?v=abc',
        '[youtube] abc: Downloading webpage',
        '[youtube] abc: Downloading tv client config',
        '[info] abc: Downloading subtitles: de',
        '[info] abc: Downloading 1 format(s): 137+140',
        '[info] Writing video subtitles to: /tmp/x/abc.de.vtt',
        '[download] Destination: /tmp/x/abc.de.vtt',
        '[download] 100% of   12.34KiB in 00:00:00 at 50.00KiB/s',
        '[download] Destination: /tmp/x/abc.f137.mp4',
        '[download]  50.0% of   10.00MiB at    2.00MiB/s ETA 00:02',
        '[download] 100% of   10.00MiB in 00:00:05 at 2.00MiB/s',
        '[download] Destination: /tmp/x/abc.f140.m4a',
        '[download] 100% of    1.00MiB in 00:00:01 at 1.00MiB/s',
        '[Merger] Merging formats into "/tmp/x/abc.mp4"',
        'Deleting original file /tmp/x/abc.f137.mp4 (pass -k to keep)',
    ]) . "\n";

    $builder = new class($transcript) implements ProcessBuilderInterface
    {
        public function __construct(private string $transcript) {}

        public function build(?string $binPath, ?string $pythonPath, array $arguments = []): Process
        {
            return new Process(['printf', '%s', $this->transcript]);
        }
    };

    $log = [];
    (new Pr0verterYoutubeDl($builder))
        ->onStage(function (string $stage) use (&$log): void {
            $log[] = 'stage ' . $stage;
        })
        ->onProgress(function (?string $target, string $percentage) use (&$log): void {
            $log[] = 'progress ' . $target . ' ' . $percentage;
        })
        ->download(Options::create()->downloadPath(sys_get_temp_dir())->url('https://www.youtube.com/watch?v=abc'));

    expect(array_values(array_unique($log)))->toBe([
        'stage reading_page',
        'stage downloading',
        'progress abc.de.vtt 100%',
        'progress abc.f137.mp4 50.0%',
        'progress abc.f137.mp4 100%',
        'progress abc.f140.m4a 100%',
        'stage merging',
    ]);
});

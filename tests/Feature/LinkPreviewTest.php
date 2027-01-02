<?php

declare(strict_types=1);

use App\Jobs\DownloadPreviewJob;
use App\Services\MediaGuard;
use App\Services\Pr0verterYoutubeDl;
use App\Services\UrlGuard;
use App\Support\LinkPreview;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use YoutubeDl\Entity\Video;
use YoutubeDl\Entity\VideoCollection;

beforeEach(function (): void {
    // TestCase lets every file through; these tests use the real guard.
    $this->app->instance(MediaGuard::class, new MediaGuard);
    app()->alias(Pr0verterYoutubeDl::class, 'pr0verter-yt-dlp');
    app()->instance(UrlGuard::class, new UrlGuard(static fn (string $host): array => match ($host) {
        'video.example' => ['93.184.215.14'],
        default => ['10.0.0.7'],
    }));
    Storage::fake('conversions');
    Session::start();
    test()->withCredentials()->withCookie(config('session.cookie'), Session::getId());
});

function fakePreviewDownload(?string $error = null, bool $isVideo = true): void
{
    test()->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use ($error, $isVideo): void {
        $mock->shouldReceive('setTimeout', 'onProgress', 'onStage')->andReturnSelf();
        $mock->shouldReceive('download')->andReturnUsing(function ($options) use ($error, $isVideo): VideoCollection {
            if ($error !== null) {
                return new VideoCollection([new Video(['error' => $error])]);
            }

            $path = $options->getDownloadPath() . '/' . basename(str_replace('%(ext)s', 'mp4', $options->toArray()['output']));

            if ($isVideo) {
                exec('ffmpeg -v error -f lavfi -i testsrc=d=1:s=64x64 -pix_fmt yuv420p -y ' . escapeshellarg($path));
            } else {
                file_put_contents($path, "#EXTM3U\nhttp://10.0.0.7/secret\n");
            }

            file_put_contents(str_replace('.mp4', '.jpg', $path), 'thumbnail');

            return new VideoCollection([new Video(['file' => new SplFileInfo($path)])]);
        });
    });
}

it('delivers a linked video for the preview, also in parts', function (): void {
    fakePreviewDownload();

    // Jobs run synchronously in tests.
    $id = $this->postJson(route('converter.preview.store'), ['url' => 'https://video.example/clip'])
        ->assertAccepted()
        ->json('id');

    $this->getJson(route('converter.preview.show', $id))
        ->assertOk()
        ->assertJson(['status' => LinkPreview::READY]);

    $this->get(route('converter.preview.file', $id))
        ->assertOk()
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('Accept-Ranges', 'bytes');

    $this->get(route('converter.preview.file', $id), ['Range' => 'bytes=0-99'])
        ->assertStatus(206)
        ->assertHeader('Content-Length', '100');

    // The thumbnail yt-dlp writes next to the video is gone.
    expect(Storage::disk('conversions')->files('previews'))->toBe(["previews/{$id}.mp4"]);
});

it('keeps the preview to the session that asked for it', function (): void {
    fakePreviewDownload();
    $id = $this->postJson(route('converter.preview.store'), ['url' => 'https://video.example/clip'])->json('id');

    $this->withCookie(config('session.cookie'), str_repeat('a', 40));

    $this->get(route('converter.preview.show', $id))->assertNotFound();
    $this->get(route('converter.preview.file', $id))->assertNotFound();
});

it('says that there is no preview when the download fails', function (?string $error, bool $isVideo): void {
    fakePreviewDownload($error, $isVideo);

    $id = $this->postJson(route('converter.preview.store'), ['url' => 'https://video.example/clip'])->json('id');

    $this->getJson(route('converter.preview.show', $id))
        ->assertJsonPath('status', LinkPreview::FAILED)
        ->assertJsonPath('message', 'Für diesen Link gibt es keine Vorschau. Du kannst die Zeiten trotzdem von Hand eintragen.');
    $this->get(route('converter.preview.file', $id))->assertNotFound();

    expect(Storage::disk('conversions')->files('previews'))->toBe([]);
})->with([
    'yt-dlp error' => ['Unsupported URL', true],
    'playlist instead of a video' => [null, false],
]);

it('rejects addresses inside the network', function (): void {
    Queue::fake();

    $this->postJson(route('converter.preview.store'), ['url' => 'http://intern.example/clip'])
        ->assertJsonValidationErrorFor('url');

    Queue::assertNothingPushed();
});

it('replaces the previous preview and ignores its late download', function (): void {
    fakePreviewDownload();
    $sessionId = Session::getId();

    $first = LinkPreview::start($sessionId);
    (new DownloadPreviewJob($first, $sessionId, 'https://video.example/1'))->handle();
    $second = LinkPreview::start($sessionId);

    expect(Storage::disk('conversions')->files('previews'))->toBe([]);

    (new DownloadPreviewJob($first, $sessionId, 'https://video.example/1'))->handle();

    expect(LinkPreview::get($sessionId))->toBe(['id' => $second, 'status' => LinkPreview::PENDING])
        ->and(Storage::disk('conversions')->files('previews'))->toBe([]);
});

it('stops a download nobody waits for any more', function (): void {
    $sessionId = Session::getId();
    $progress = null;

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use (&$progress, $sessionId): void {
        $mock->shouldReceive('setTimeout', 'onStage')->andReturnSelf();
        $mock->shouldReceive('onProgress')->andReturnUsing(function (callable $callback) use (&$progress, $mock) {
            $progress = $callback;

            return $mock;
        });
        $mock->shouldReceive('download')->once()->andReturnUsing(function () use (&$progress, $sessionId): never {
            LinkPreview::start($sessionId);
            $progress();

            throw new LogicException('The download went on.');
        });
    });
    Log::spy();

    $first = LinkPreview::start($sessionId);
    (new DownloadPreviewJob($first, $sessionId, 'https://video.example/1'))->handle();

    Log::shouldHaveReceived('info')->withArgs(
        static fn (string $message, array $context): bool => str_starts_with($context['exception'] ?? '', 'Preview replaced'),
    )->once();
});

it('never serves a preview as a web page', function (): void {
    fakePreviewDownload();
    $id = $this->postJson(route('converter.preview.store'), ['url' => 'https://video.example/clip'])->json('id');

    Storage::disk('conversions')->put("previews/{$id}.mp4", '<!DOCTYPE html><html><script>alert(1)</script></html>');

    $this->get(route('converter.preview.file', $id))
        ->assertHeader('Content-Type', 'video/mp4')
        ->assertHeader('X-Content-Type-Options', 'nosniff');
});

it('has workers for every queue the jobs use', function (): void {
    Queue::fake();
    DownloadPreviewJob::dispatch('id', 'session', 'https://video.example/1');

    Queue::assertPushedOn('previews', DownloadPreviewJob::class);

    foreach (['production', 'local'] as $environment) {
        expect(config("horizon.environments.{$environment}"))->toHaveKeys(['converter', 'downloader', 'previews']);
    }
});

it('limits how many previews a visitor can load', function (): void {
    Queue::fake();

    foreach (range(1, 6) as $ignored) {
        $this->postJson(route('converter.preview.store'), ['url' => 'https://video.example/clip'])->assertAccepted();
    }

    $this->postJson(route('converter.preview.store'), ['url' => 'https://video.example/clip'])->assertTooManyRequests();
});

it('removes old previews in the hourly cleanup', function (): void {
    $disk = Storage::disk('conversions');
    $disk->put('previews/old.mp4', 'x');
    $disk->put('previews/new.mp4', 'x');
    $disk->put('subs/old.de.srt', 'x');
    touch($disk->path('previews/old.mp4'), now()->subHours(3)->timestamp);
    touch($disk->path('subs/old.de.srt'), now()->subHours(3)->timestamp);

    $this->artisan('app:cleanup')->assertSuccessful();

    expect($disk->files('previews'))->toBe(['previews/new.mp4'])
        ->and($disk->files('subs'))->toBe([]);
});

it('rejects trim times that make no sense', function (array $times, string $field): void {
    Queue::fake();

    $this->post(route('converter.start'), [
        'url' => 'https://video.example/clip',
        'audio' => true,
        'audioQuality' => 1.0,
        'maxSize' => 2000,
        ...$times,
    ])->assertSessionHasErrors($field);
})->with([
    'no time' => [['trimStart' => 'abc'], 'trimStart'],
    'end before start' => [['trimStart' => '1:00', 'trimEnd' => '0:30'], 'trimEnd'],
    'same time' => [['trimStart' => '0:30,5', 'trimEnd' => '0:30,5'], 'trimEnd'],
]);

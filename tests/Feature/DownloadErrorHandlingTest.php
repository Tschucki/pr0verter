<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Enums\SubtitleMode;
use App\Jobs\ConversionJob;
use App\Jobs\DownloadVideoJob;
use App\Models\Conversion;
use App\Models\Statistic;
use App\Services\Pr0verterYoutubeDl;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use YoutubeDl\Entity\Video;
use YoutubeDl\Entity\VideoCollection;
use YoutubeDl\Options;
use YoutubeDl\Process\ProcessBuilderInterface;

beforeEach(function (): void {
    app()->alias(Pr0verterYoutubeDl::class, 'pr0verter-yt-dlp');

    Storage::fake('conversions');
});

function downloadErrorConversion(): Conversion
{
    // Quietly: the observer would otherwise start a real download right away.
    return Conversion::factory()->createQuietly([
        'file_id' => null,
        'url' => 'https://example.com/video',
        'status' => ConversionStatus::PENDING,
        'subtitle_mode' => SubtitleMode::None,
        'audio_quality' => 1.0,
    ]);
}

it('cuts a long error message to the column length', function (): void {
    $conversion = downloadErrorConversion();

    $conversion->update(['error_message' => str_repeat('ä', 400)]);

    $stored = $conversion->fresh()->error_message;

    expect(mb_strlen($stored))->toBe(Conversion::ERROR_MESSAGE_MAX_LENGTH)
        ->and($stored)->toEndWith('…');
});

it('stores a long yt-dlp error instead of failing on the column', function (): void {
    $conversion = downloadErrorConversion();
    $error = '[generic] ' . str_repeat('x', 300) . ': [Errno 36] File name too long';

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use ($error): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->andReturn(new VideoCollection([new Video(['error' => $error])]));
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    $conversion->refresh();

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->error_message)->toBe('Der Dateiname der Quelle ist zu lang.')
        ->and($conversion->error_details)->toBe($error);
});

it('names the download after the conversion, not the video title', function (): void {
    $conversion = downloadErrorConversion();
    $options = null;

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use (&$options): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->andReturnUsing(function (Options $given) use (&$options): VideoCollection {
            $options = $given;

            return new VideoCollection([new Video(['error' => 'stop here'])]);
        });
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    expect($options->toArray()['output'])->toEndWith('/' . $conversion->id . '.%(ext)s');
});

it('explains a download timeout and does not report it', function (): void {
    Exceptions::fake();
    config(['converter.download.timeout' => 600]);
    $conversion = downloadErrorConversion();

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->andThrow(new ProcessTimedOutException(new Process(['yt-dlp']), ProcessTimedOutException::TYPE_GENERAL));
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    expect($conversion->fresh()->error_message)
        ->toBe('Der Download hat länger als 10 Minuten gedauert und wurde abgebrochen.');

    Exceptions::assertNotReported(ProcessTimedOutException::class);
});

it('reports unexpected download errors', function (): void {
    Exceptions::fake();
    $conversion = downloadErrorConversion();

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->andThrow(new RuntimeException('disk full'));
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    expect($conversion->fresh())
        ->status->toBe(ConversionStatus::FAILED)
        ->error_message->toBe('Beim Download ist ein Fehler aufgetreten.')
        ->error_details->toBe('RuntimeException: disk full');

    Exceptions::assertReported(RuntimeException::class);
});

/**
 * @return array<int, string>
 */
function ytDlpArguments(?string $configLocation): array
{
    $arguments = [];

    $builder = new class($arguments) implements ProcessBuilderInterface
    {
        public function __construct(public array &$arguments) {}

        public function build(?string $binPath, ?string $pythonPath, array $arguments = []): Process
        {
            $this->arguments = $arguments;

            return new Process(['true']);
        }
    };

    (new Pr0verterYoutubeDl($builder))
        ->setConfigLocation($configLocation)
        ->download(Options::create()->downloadPath(sys_get_temp_dir())->url('https://example.com/video'));

    return $arguments;
}

it('passes an existing yt-dlp config file in spite of --ignore-config', function (): void {
    $config = tempnam(sys_get_temp_dir(), 'ytdlp');
    file_put_contents($config, "--js-runtimes node\n");

    try {
        $arguments = ytDlpArguments($config);
    } finally {
        unlink($config);
    }

    $index = array_search('--config-locations', $arguments, true);

    expect($index)->not->toBeFalse()
        ->and($arguments[$index + 1])->toBe($config);
});

it('keeps playlist metadata from taking the video file name', function (): void {
    expect(ytDlpArguments(null))->toContain('--no-write-playlist-metafiles');
});

it('skips the yt-dlp config file when it does not exist', function (): void {
    expect(ytDlpArguments('/does/not/exist.conf'))->not->toContain('--config-locations');
});

/**
 * @return array<int, string>
 */
function ytDlpArgumentsWithConfig(string $content): array
{
    $config = tempnam(sys_get_temp_dir(), 'ytdlp');
    file_put_contents($config, $content);

    try {
        return ytDlpArguments($config);
    } finally {
        unlink($config);
    }
}

it('sends every download through the guarded proxy', function (): void {
    $arguments = ytDlpArguments(null);
    $index = array_search('--proxy', $arguments, true);

    expect($index)->not->toBeFalse()
        ->and($arguments[$index + 1])->toMatch('#^http://127\.0\.0\.1:\d+$#')
        ->and($arguments)->not->toContain('--source-address');
});

it('still reaches the proxy when the config file binds an address', function (string $option): void {
    $arguments = ytDlpArgumentsWithConfig("# comment\n{$option}\n");

    expect($arguments)->toContain('--proxy')
        ->and($arguments[array_search('--source-address', $arguments, true) + 1])->toBe('127.0.0.1');
})->with(['-6', '--force-ipv4', '--source-address 127.0.0.1']);

it('leaves a proxy from the config file alone', function (): void {
    Log::spy();

    expect(ytDlpArgumentsWithConfig("--proxy socks5://proxy.example:1080\n"))->not->toContain('--proxy')
        ->and(ytDlpArgumentsWithConfig("# --proxy socks5://proxy.example:1080\n"))->toContain('--proxy');

    Log::shouldHaveReceived('warning')->once();
});

it('can switch the proxy off', function (): void {
    config(['converter.download.guard_network' => false]);

    expect(ytDlpArguments(null))->not->toContain('--proxy');
});

it('keeps technical details out of what the browser gets', function (): void {
    $conversion = downloadErrorConversion();
    $conversion->update(['error_message' => 'Kurz', 'error_details' => '/home/pr0verter/storage/secret.mp4']);

    expect($conversion->fresh()->toArray())->not->toHaveKey('error_details');
});

it('stores the technical details in the statistics', function (): void {
    $conversion = downloadErrorConversion();
    $conversion->update(['error_message' => 'Kurz', 'error_details' => 'yt-dlp said no']);

    expect(Statistic::where('conversion_id', $conversion->id)->value('error_details'))->toBe('yt-dlp said no');
});

it('retries a YouTube format error once without cookies', function (): void {
    $conversion = downloadErrorConversion();
    $calls = [];

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use (&$calls): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->twice()->andReturnUsing(function (Options $options) use (&$calls): VideoCollection {
            $calls[] = $options->toArray()['cookies'];

            return new VideoCollection([new Video([
                'error' => count($calls) === 1
                    ? '[youtube] abc: Requested format is not available. Use --list-formats for a list of available formats'
                    : '[youtube] abc: Sign in to confirm you are not a bot',
            ])]);
        });
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    expect($calls[0])->not->toBeNull()
        ->and($calls[1])->toBeNull()
        // The first error says more than the one from the retry.
        ->and($conversion->fresh()->error_message)->toBe('Für dieses Video wurde kein ladbares Format gefunden. Versuch es später noch einmal.');
});

it('does not retry other download errors', function (): void {
    $conversion = downloadErrorConversion();

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->once()->andReturn(new VideoCollection([new Video(['error' => 'Unsupported URL: https://example.com'])]));
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    expect($conversion->fresh()->error_message)->toBe('Diese Seite wird nicht unterstützt.');
});

it('continues with the video when the retry without cookies works', function (): void {
    Bus::fake([ConversionJob::class]);
    $conversion = downloadErrorConversion();

    Storage::disk('conversions')->put($conversion->id . '.mp4', 'downloaded-bytes');
    $downloaded = Mockery::mock(Video::class);
    $downloaded->shouldReceive('getFile')->andReturn(new SplFileInfo(Storage::disk('conversions')->path($conversion->id . '.mp4')));
    $downloaded->shouldReceive('getError')->andReturn(null);

    $this->mock(Pr0verterYoutubeDl::class, function (MockInterface $mock) use ($downloaded): void {
        $mock->shouldReceive('onProgress')->andReturnSelf();
        $mock->shouldReceive('onStage')->andReturnSelf();
        $mock->shouldReceive('download')->twice()->andReturn(
            new VideoCollection([new Video(['error' => '[youtube] abc: Requested format is not available'])]),
            new VideoCollection([$downloaded]),
        );
        $mock->shouldReceive('getThumbnailPath')->andReturn(null);
    });

    DownloadVideoJob::dispatchSync($conversion->id);

    $conversion->refresh();

    expect($conversion->status)->toBe(ConversionStatus::PREPARING)
        ->and($conversion->file_id)->not->toBeNull()
        ->and($conversion->error_details)->toBeNull()
        ->and($conversion->error_message)->toBeNull();

    Bus::assertDispatched(ConversionJob::class);
});

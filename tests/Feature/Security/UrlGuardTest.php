<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Jobs\DownloadVideoJob;
use App\Models\Conversion;
use App\Services\Pr0verterYoutubeDl;
use App\Services\UrlGuard;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Session;

/**
 * @param  array<string, list<string>>  $dns
 */
function urlGuardWithDns(array $dns): UrlGuard
{
    return new UrlGuard(static fn (string $host): array => $dns[$host] ?? []);
}

it('blocks addresses inside the server or its network', function (string $url): void {
    $guard = urlGuardWithDns([
        'video.example' => ['93.184.215.14'],
        'rebind.example' => ['93.184.215.14', '10.0.0.7'],
        'redis' => ['172.18.0.3'],
        'v6.example' => ['fd00::1'],
    ]);

    expect($guard->check($url))->not->toBeNull();
})->with([
    'loopback' => 'http://127.0.0.1/robots.txt',
    'loopback v6' => 'http://[::1]/',
    'ipv4 mapped v6' => 'http://[::ffff:127.0.0.1]/',
    'nat64' => 'http://[64:ff9b::a00:1]/',
    '6to4' => 'http://[2002:7f00:1::]/',
    'cloud metadata' => 'http://169.254.169.254/latest/meta-data/',
    'private network' => 'http://192.168.1.10/',
    'carrier nat' => 'http://100.64.0.1/',
    'unspecified' => 'http://0.0.0.0/',
    'localhost' => 'http://localhost/',
    'sub.localhost' => 'http://app.localhost/',
    'internal docker host' => 'http://redis/',
    'host with one private address' => 'https://rebind.example/video',
    'unique local v6' => 'https://v6.example/',
    'unresolvable host' => 'https://nothing.example/',
    'database port' => 'http://video.example:3306/',
    'file scheme' => 'file:///etc/passwd',
    'gopher scheme' => 'gopher://video.example/',
    'credentials' => 'https://user:secret@video.example/',
    'line break' => "https://video.example/\nfoo",
]);

it('lets public video URLs through', function (string $url): void {
    $guard = urlGuardWithDns(['www.youtube.com' => ['142.250.185.78', '2a00:1450:4001:82b::200e'], 'v.redd.it' => ['151.101.1.140']]);

    expect($guard->check($url))->toBeNull();
})->with([
    'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
    'http://www.youtube.com:80/watch?v=x',
    'https://v.redd.it/abc123',
    'https://142.250.185.78/video.mp4',
]);

it('rejects an internal URL when a conversion is started', function (): void {
    Queue::fake();
    $this->app->instance(UrlGuard::class, urlGuardWithDns([]));

    $this->from(route('home'))->post(route('converter.start'), [
        'url' => 'http://127.0.0.1:80/robots.txt',
        'audio' => true,
        'audioQuality' => 1.0,
    ])->assertSessionHasErrors('url');

    expect(Conversion::count())->toBe(0);
    Queue::assertNothingPushed();
});

it('checks the URL again before yt-dlp runs', function (): void {
    Session::start();

    $conversion = Conversion::factory()->create([
        'session_id' => Session::getId(),
        'file_id' => null,
        'url' => 'https://rebind.example/video',
        'status' => ConversionStatus::PENDING,
        'audio_quality' => 1.0,
    ]);

    // The host now resolves into the private network.
    $this->app->instance(UrlGuard::class, urlGuardWithDns(['rebind.example' => ['10.0.0.7']]));

    $this->mock(Pr0verterYoutubeDl::class)->shouldNotReceive('download');
    app()->alias(Pr0verterYoutubeDl::class, 'pr0verter-yt-dlp');

    DownloadVideoJob::dispatchSync($conversion->id);

    expect($conversion->refresh()->status)->toBe(ConversionStatus::FAILED);
});

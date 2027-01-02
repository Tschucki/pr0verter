<?php

declare(strict_types=1);

use App\Models\Conversion;
use App\Models\SourceRedirect;
use App\Models\Statistic;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function stripStoredUrls(): void
{
    (require database_path('migrations/2027_01_02_120000_strip_tracking_parameters_from_stored_urls.php'))->up();
}

it('cleans URLs that were stored with tracking parameters', function (): void {
    $tracked = 'https://youtu.be/dQw4w9WgXcQ?si=AbC';
    $conversion = Conversion::factory()->create(['url' => $tracked]);
    $statistic = Statistic::factory()->create(['url' => $tracked]);
    $redirect = SourceRedirect::create(['conversion_id' => (string) Str::uuid(), 'url' => $tracked]);

    stripStoredUrls();

    expect([$conversion->refresh()->url, $statistic->refresh()->url, $redirect->refresh()->url])
        ->each->toBe('https://youtu.be/dQw4w9WgXcQ');
});

it('leaves everything else as it is', function (): void {
    $signed = Statistic::factory()->create(['url' => 'https://cdn.example/v.mp4?b=%2f&si=sig%3D']);
    $upload = Statistic::factory()->create(['url' => null]);
    $redirect = SourceRedirect::create(['conversion_id' => (string) Str::uuid(), 'url' => 'https://youtu.be/dQw4w9WgXcQ?si=AbC']);
    $consentedAt = $redirect->refresh()->updated_at;

    $this->travel(1)->days();
    stripStoredUrls();

    expect($signed->refresh()->url)->toBe('https://cdn.example/v.mp4?b=%2f&si=sig%3D')
        ->and($upload->refresh()->url)->toBeNull()
        ->and($redirect->refresh()->updated_at->equalTo($consentedAt))->toBeTrue();
});

it('reaches every row when there are more than one batch', function (): void {
    DB::table('source_redirects')->insert(array_map(static fn (int $i): array => [
        'conversion_id' => (string) Str::uuid(),
        'url' => "https://www.instagram.com/reel/{$i}/?igsh=abc",
    ], range(1, 2100)));

    stripStoredUrls();

    expect(SourceRedirect::where('url', 'like', '%igsh%')->count())->toBe(0)
        ->and(SourceRedirect::count())->toBe(2100);
});

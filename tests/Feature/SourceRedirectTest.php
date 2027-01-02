<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Models\Conversion;
use App\Models\File;
use App\Models\SourceRedirect;
use App\Models\Statistic;
use App\Services\UrlGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

const SOURCE_URL = 'https://example.com/watch?v=abc&t=10';

beforeEach(function (): void {
    Storage::fake('conversions');
    Storage::fake('local');

    $this->sessionId = (string) Str::random(40);
});

function finishedConversion(string $sessionId, array $attributes = []): Conversion
{
    $file = File::factory()->create(['session_id' => $sessionId, 'public' => true, 'filename' => 'clip.mp4']);
    Storage::disk('conversions')->put('clip.mp4', 'video');

    return Conversion::factory()->create([
        'session_id' => $sessionId,
        'file_id' => $file->id,
        'url' => SOURCE_URL,
        'status' => ConversionStatus::FINISHED,
        'downloadable' => true,
        ...$attributes,
    ]);
}

function allowSourceRedirect(string $sessionId, Conversion $conversion, bool $allowed = true)
{
    return test()->withCredentials()
        ->withCookie(config('session.cookie'), $sessionId)
        ->patchJson(route('conversions.source-redirect', $conversion), ['allowed' => $allowed]);
}

it('serves the file as long as it exists', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk()->assertJson(['redirects_to_source' => true]);

    $this->get(route('conversions.download', $conversion))->assertOk()->assertDownload('clip.mp4');
});

it('names the source after the cleanup when the user allowed it', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();

    $this->travel(3)->hours();
    $this->artisan('app:cleanup')->assertSuccessful();

    expect(Conversion::find($conversion->id))->toBeNull();
    $this->get(route('conversions.download', $conversion->id))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('SourceNotice', false)->where('url', SOURCE_URL));
});

it('does not lend its name to the source', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();
    $conversion->delete();

    // No automatic redirect, no search ranking, no framing by other sites.
    $this->get(route('conversions.download', $conversion->id))
        ->assertOk()
        ->assertHeaderMissing('Location')
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
});

it('never publishes the source without permission', function (): void {
    $conversion = finishedConversion($this->sessionId);

    $this->travel(3)->hours();
    $this->artisan('app:cleanup')->assertSuccessful();

    $this->get(route('conversions.download', $conversion->id))->assertNotFound();
    expect(SourceRedirect::count())->toBe(0);
});

it('still names the source when the session row is gone', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();

    // The cascade removes file and conversion without model events.
    DB::table('sessions')->where('id', $this->sessionId)->delete();

    expect(Conversion::find($conversion->id))->toBeNull();
    $this->get(route('conversions.download', $conversion->id))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('SourceNotice', false)->where('url', SOURCE_URL));
});

it('names the source when only the file on disk is gone', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();
    Storage::disk('conversions')->delete('clip.mp4');

    $this->get(route('conversions.download', $conversion))->assertOk()->assertInertia(fn (AssertableInertia $page) => $page->component('SourceNotice', false)->where('url', SOURCE_URL));
});

it('stops naming the source when the user takes the permission back', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();
    allowSourceRedirect($this->sessionId, $conversion, false)->assertOk()->assertJson(['redirects_to_source' => false]);
    $conversion->delete();

    $this->get(route('conversions.download', $conversion->id))->assertNotFound();
});

it('takes the permission back together with the public link', function (): void {
    $conversion = finishedConversion($this->sessionId);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();

    $this->withCredentials()
        ->withCookie(config('session.cookie'), $this->sessionId)
        ->patchJson(route('conversions.toggle-public', $conversion))
        ->assertOk()
        ->assertJson(['public' => false, 'redirects_to_source' => false]);

    $conversion->delete();

    $this->get(route('conversions.download', $conversion->id))->assertNotFound();
});

it('keeps the permission when the link is shared afterwards', function (): void {
    $conversion = finishedConversion($this->sessionId);
    $conversion->file->update(['public' => false]);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();

    $this->withCredentials()
        ->withCookie(config('session.cookie'), $this->sessionId)
        ->patchJson(route('conversions.toggle-public', $conversion))
        ->assertOk()
        ->assertJson(['public' => true, 'redirects_to_source' => true]);
});

it('refuses the permission from another session', function (): void {
    $conversion = finishedConversion($this->sessionId);

    allowSourceRedirect((string) Str::random(40), $conversion)->assertForbidden();

    expect(SourceRedirect::count())->toBe(0);
});

it('refuses the permission for uploads and unfinished conversions', function (array $attributes, int $status): void {
    $conversion = finishedConversion($this->sessionId, $attributes);

    allowSourceRedirect($this->sessionId, $conversion)->assertStatus($status);

    expect(SourceRedirect::count())->toBe(0);
})->with([
    'upload' => [['url' => null], 404],
    'failed' => [['status' => ConversionStatus::FAILED], 403],
]);

it('answers 404 for unknown and malformed links', function (string $id): void {
    $this->get('/conversions/download/' . $id)->assertNotFound();
})->with(['0199f3a0-0000-7000-8000-000000000000', 'not-a-uuid']);

it('tells the page whether the source may be named', function (): void {
    $conversion = finishedConversion($this->sessionId);

    expect($conversion->toArray()['redirects_to_source'])->toBeFalse();

    allowSourceRedirect($this->sessionId, $conversion)->assertOk();

    expect($conversion->toArray()['redirects_to_source'])->toBeTrue();
});

it('does not name who shared the source of an older conversion', function (): void {
    $conversion = finishedConversion($this->sessionId, ['url' => 'https://youtu.be/dQw4w9WgXcQ?si=AbC']);
    allowSourceRedirect($this->sessionId, $conversion)->assertOk();

    expect(SourceRedirect::sole()->url)->toBe('https://youtu.be/dQw4w9WgXcQ');
});

it('never stores or names who shared the source', function (): void {
    Queue::fake();
    $this->app->instance(UrlGuard::class, new UrlGuard(static fn (): array => ['93.184.215.14']));

    $this->from(route('home'))->post(route('converter.start'), [
        'url' => 'https://www.instagram.com/reel/DAbc123/?igsh=MWQ1ZGUxMzBkMA==',
        'audio' => true,
        'audioQuality' => 1.0,
    ])->assertRedirect(route('conversions.list'));

    $cleanUrl = 'https://www.instagram.com/reel/DAbc123/';
    $conversion = Conversion::sole();

    expect($conversion->url)->toBe($cleanUrl)
        ->and(Statistic::where('conversion_id', $conversion->id)->value('url'))->toBe($cleanUrl);

    $conversion->update(['status' => ConversionStatus::FINISHED]);
    allowSourceRedirect($conversion->session_id, $conversion)->assertOk();

    expect(SourceRedirect::sole()->url)->toBe($cleanUrl);
});

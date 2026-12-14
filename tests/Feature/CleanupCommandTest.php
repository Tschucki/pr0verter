<?php

declare(strict_types=1);

use App\Console\Commands\Cleanup;
use App\Enums\ConversionStatus;
use App\Models\Conversion;
use App\Models\File;
use App\Models\Statistic;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    Storage::fake('conversions');
    Storage::fake('local');
});

it('deletes old conversions and their files without orphaning statistics', function (): void {
    $this->travel(-3)->hours();
    $conversion = Conversion::factory()->create(['status' => ConversionStatus::FINISHED]);
    $this->travelBack();

    expect(Statistic::where('conversion_id', $conversion->id)->exists())->toBeTrue();

    $this->artisan('app:cleanup')->assertSuccessful();

    expect(Conversion::find($conversion->id))->toBeNull()
        ->and(File::find($conversion->file_id))->toBeNull()
        ->and(Statistic::count())->toBe(1)
        ->and(Statistic::first()->conversion_id)->toBeNull();
});

it('deletes recent conversions whose file is being cleaned up', function (): void {
    $this->travel(-3)->hours();
    $file = File::factory()->create();
    $this->travelBack();

    $conversion = Conversion::factory()->create([
        'file_id' => $file->id,
        'session_id' => $file->session_id,
    ]);

    $this->artisan('app:cleanup')->assertSuccessful();

    expect(Conversion::find($conversion->id))->toBeNull()
        ->and(Statistic::count())->toBe(1);
});

it('keeps the output of a running encode', function (): void {
    $file = File::factory()->create(['filename' => 'abc-123.mp4', 'extension' => 'mp4']);
    Storage::disk('conversions')->put('abc-123.mp4', 'input');
    Storage::disk('conversions')->put('abc-123_converted.mp4', 'output');
    touch(Storage::disk('conversions')->path('abc-123_converted.mp4'), now()->subHours(3)->timestamp);

    $this->artisan('app:cleanup')->assertSuccessful();

    expect(File::find($file->id))->not->toBeNull();
    Storage::disk('conversions')->assertExists(['abc-123.mp4', 'abc-123_converted.mp4']);
});

it('keeps recent files without a row and deletes old ones', function (): void {
    Storage::disk('conversions')->put('downloading.f137.mp4.part', 'partial');
    Storage::disk('conversions')->put('stale.mp4', 'old');
    touch(Storage::disk('conversions')->path('stale.mp4'), now()->subHours(3)->timestamp);

    $this->artisan('app:cleanup')->assertSuccessful();

    Storage::disk('conversions')->assertExists('downloading.f137.mp4.part');
    Storage::disk('conversions')->assertMissing('stale.mp4');
});

it('deletes the converted output together with the file row', function (): void {
    $file = File::factory()->create(['filename' => 'abc-124.mp4', 'extension' => 'mp4']);
    Storage::disk('conversions')->put('abc-124.mp4', 'input');
    Storage::disk('conversions')->put('abc-124_converted.mp4', 'output');

    $file->delete();

    Storage::disk('conversions')->assertMissing(['abc-124.mp4', 'abc-124_converted.mp4']);
});

it('maps every variant of a stored file to its base name', function (string $fileName): void {
    expect(Cleanup::baseName($fileName))->toBe('abc-123');
})->with(['abc-123.mp4', 'abc-123_converted.mp4', 'abc-123-converted.mp4', 'abc-123.f137.mp4.part', 'abc-123.mp3']);

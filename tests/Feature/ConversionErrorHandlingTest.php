<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Enums\VideoCodec;
use App\Jobs\ConversionJob;
use App\Models\Conversion;
use App\Models\File;
use App\Services\VideoAnalysisService;
use App\ValueObjects\VideoMetadata;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use Mockery\MockInterface;

it('fails a broken file with a readable message when building the operations probes it', function (): void {
    Exceptions::fake();
    Storage::fake('conversions');
    Storage::disk('conversions')->put('broken.mp4', 'this is not a video');

    $conversion = Conversion::factory()->create([
        'status' => ConversionStatus::PENDING,
        'audio_quality' => 1.0,
        // Skips the source thumbnail, which would probe the file first.
        'thumbnail_path' => 'thumbnails/existing.jpg',
        'file_id' => fn () => File::factory()->create(['filename' => 'broken.mp4', 'disk' => 'conversions'])->id,
    ]);

    // The analysis passes (a header FFprobe could read), the file breaks later.
    $this->mock(VideoAnalysisService::class, function (MockInterface $mock): void {
        $mock->shouldReceive('analyze')->andReturn(new VideoMetadata(1280, 720, 10.0, VideoCodec::H264, null, 30.0, 0, null));
    });

    (new ConversionJob($conversion->id))->handle();

    $conversion->refresh();

    expect($conversion->status)->toBe(ConversionStatus::FAILED)
        ->and($conversion->error_message)->toBe('Die Datei ist beschädigt oder kein gültiges Video.')
        ->and($conversion->error_details)->toContain('broken.mp4');

    // A broken upload is the user's file, not an application error.
    Exceptions::assertNothingReported();
});

it('keeps the reason when the worker gives up on a conversion', function (): void {
    $conversion = Conversion::factory()->create([
        'status' => ConversionStatus::PROCESSING,
        'audio_quality' => 1.0,
    ]);

    (new ConversionJob($conversion->id))->failed(new MaxAttemptsExceededException('App\Jobs\ConversionJob has timed out.'));

    expect($conversion->fresh())
        ->error_message->toBe('Die Konvertierung hat zu lange gedauert oder wurde unterbrochen.')
        ->error_details->toContain('has timed out');
});

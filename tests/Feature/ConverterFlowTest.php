<?php

declare(strict_types=1);

use App\Enums\ConversionStatus;
use App\Enums\EncodingMode;
use App\Enums\SpeedMode;
use App\Enums\SubtitleMode;
use App\Events\FileUploadSuccessful;
use App\Jobs\ConversionJob;
use App\Models\Conversion;
use App\Models\File;
use App\Models\Statistic;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format as FFProbeFormat;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;

beforeEach(function (): void {
    // The Inertia root view loads the Vite manifest — CI doesn't run `npm run
    // build`, so stub Vite to no-ops for this test.
    $this->withoutVite();

    // VideoRule probes the upload via FFprobe — fake the binary so a hollow
    // UploadedFile passes validation.
    $format = Mockery::mock(FFProbeFormat::class);
    $format->shouldReceive('get')->with('duration')->andReturn(10.0);

    $probe = Mockery::mock(FFProbe::class);
    $probe->shouldReceive('format')->andReturn($format);

    app()->instance(FFProbe::class, $probe);
});

it('completes the upload → start → redirect → list → job dispatch flow', function (): void {
    Storage::fake('conversions');
    Bus::fake([ConversionJob::class]);
    Event::fake([FileUploadSuccessful::class]);

    // files.session_id is FK-constrained to sessions.id: the controller stores
    // the fresh session row before inserting, so no FK workaround is needed.
    expect(DB::table('sessions')->count())->toBe(0);

    $upload = UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4');

    $response = $this
        ->from(route('home'))
        ->post(route('converter.start'), [
            'file' => $upload,
            'audio' => true,
            'audioQuality' => 1.0,
            'maxSize' => 200,
            'audio_only' => false,
            'subtitleMode' => 'soft',
        ]);

    $response->assertRedirect(route('conversions.list'));

    $file = File::sole();
    $conversion = Conversion::sole();

    Storage::disk('conversions')->assertExists($file->filename);

    expect($file->disk)->toBe('conversions');
    expect($file->session_id)->toBe($conversion->session_id);

    expect($conversion)
        ->status->toBe(ConversionStatus::PENDING)
        ->file_id->toBe($file->id)
        ->subtitle_mode->toBe(SubtitleMode::Soft)
        ->audio->toBeTrue()
        ->audio_only->toBeFalse()
        ->max_size->toBe(200);

    Event::assertDispatched(FileUploadSuccessful::class);
    Bus::assertDispatched(
        ConversionJob::class,
        fn (ConversionJob $job): bool => $job->uniqueId() === $conversion->id,
    );

    // Follow the redirect to confirm the list page renders (Inertia HTML).
    $list = $this->get(route('conversions.list'));
    $list->assertOk()
        ->assertSee('Converter\/List', false);
});

it('stores the playback speed of a new conversion', function (): void {
    Storage::fake('conversions');
    Bus::fake([ConversionJob::class]);
    Event::fake([FileUploadSuccessful::class]);

    $this->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
        'speedMode' => 'manual',
        'playbackSpeed' => 1.5,
    ])->assertRedirect(route('conversions.list'));

    expect(Conversion::sole()->refresh())
        ->speed_mode->toBe(SpeedMode::Manual)
        ->playback_speed->toBe(1.5);
});

it('stores the encoding mode and falls back to the fast one', function (array $input, EncodingMode $expected): void {
    Storage::fake('conversions');
    Bus::fake([ConversionJob::class]);
    Event::fake([FileUploadSuccessful::class]);

    $this->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
        ...$input,
    ])->assertRedirect(route('conversions.list'));

    $conversion = Conversion::sole()->refresh();

    expect($conversion->encoding_mode)->toBe($expected)
        ->and(Statistic::where('conversion_id', $conversion->id)->sole()->encoding_mode)->toBe($expected);
})->with([
    'best' => [['encodingMode' => 'best'], EncodingMode::Best],
    'nothing chosen' => [[], EncodingMode::Fast],
    'audio only' => [['encodingMode' => 'best', 'audio_only' => true], EncodingMode::Fast],
]);

it('rejects an unknown encoding mode', function (): void {
    Storage::fake('conversions');

    $this->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
        'encodingMode' => 'ultra',
    ])->assertSessionHasErrors('encodingMode');
});

it('rejects a manual speed outside the allowed range', function (): void {
    Storage::fake('conversions');

    $this->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
        'speedMode' => 'manual',
        'playbackSpeed' => 10,
    ])->assertSessionHasErrors('playbackSpeed');

    expect(Conversion::count())->toBe(0);
});

it('stores a target duration for the fit mode', function (): void {
    Storage::fake('conversions');
    Bus::fake([ConversionJob::class]);
    Event::fake([FileUploadSuccessful::class]);

    $this->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
        'speedMode' => 'fit',
        'targetDuration' => '5:00',
    ])->assertRedirect(route('conversions.list'));

    expect(Conversion::sole()->refresh())
        ->speed_mode->toBe(SpeedMode::Fit)
        ->target_duration->toBe(300);
});

it('rejects a target duration above the maximum', function (string $input): void {
    Storage::fake('conversions');

    $this->post(route('converter.start'), [
        'file' => UploadedFile::fake()->create('clip.mp4', 1024, 'video/mp4'),
        'audio' => true,
        'audioQuality' => 1.0,
        'speedMode' => 'fit',
        'targetDuration' => $input,
    ])->assertSessionHasErrors('targetDuration');

    expect(Conversion::count())->toBe(0);
})->with(['too long' => ['10:01'], 'no time' => ['bald']]);

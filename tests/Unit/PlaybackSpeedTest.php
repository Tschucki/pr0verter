<?php

declare(strict_types=1);

use App\Conversion\Formats\H264FormatWithSubs;
use App\Conversion\MediaOperations\MultiSegmentTrimOperation;
use App\Conversion\MediaOperations\PlaybackSpeedFilterOperation;
use App\Conversion\MediaOperations\TrimFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Enums\QualityTier;
use App\Enums\SpeedMode;
use App\Models\Conversion;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\Filters\Video\ClipFilter;
use FFMpeg\Filters\Video\VideoFilters;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;
use Tests\TestCase;

uses(TestCase::class);

function speedConversion(array $attributes): Conversion
{
    $conversion = new Conversion(array_merge(['audio' => true], $attributes));
    $conversion->setRelation('file', (object) ['disk' => 'conversions', 'filename' => 'clip.mp4']);

    return $conversion;
}

it('keeps the speed without a mode', function (): void {
    expect(PlaybackSpeed::resolve(speedConversion(['metadata' => ['duration' => 900]])))->toBe(1.0);
});

it('uses the manual factor within the allowed range', function (float $input, float $expected): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Manual, 'playback_speed' => $input]);

    expect(PlaybackSpeed::resolve($conversion))->toBe($expected);
})->with([
    'faster' => [1.5, 1.5],
    'slower' => [0.75, 0.75],
    'above the maximum' => [10.0, 4.0],
    'below the minimum' => [0.1, 0.5],
]);

it('fits a 12 minute video into 10 minutes', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'metadata' => ['duration' => 720]]);

    expect(PlaybackSpeed::resolve($conversion))->toBe(1.2);
});

it('rounds the fit factor up so the output stays under the limit', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'metadata' => ['duration' => 700]]);

    $speed = PlaybackSpeed::resolve($conversion);

    expect($speed)->toBe(1.167)
        ->and(700 / $speed)->toBeLessThanOrEqual(600.0);
});

it('does not touch a video that already fits', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'metadata' => ['duration' => 590]]);

    expect(PlaybackSpeed::resolve($conversion))->toBe(1.0);
});

it('fits only the trimmed range', function (): void {
    // 20 minutes of source, 1:00 to 13:00 selected: 12 minutes.
    $conversion = speedConversion([
        'speed_mode' => SpeedMode::Fit,
        'metadata' => ['duration' => 1200],
        'trim_start' => 60,
        'trim_end' => 780,
    ]);

    expect(PlaybackSpeed::resolve($conversion))->toBe(1.2);
});

it('fits the sum of the segments', function (): void {
    $conversion = speedConversion([
        'speed_mode' => SpeedMode::Fit,
        'metadata' => ['duration' => 3000],
        'segments' => [['start' => 0, 'duration' => 400], ['start' => 1000, 'duration' => 500]],
    ]);

    expect(PlaybackSpeed::resolve($conversion))->toBe(1.5);
});

it('caps the fit factor at the maximum', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'metadata' => ['duration' => 3600]]);

    expect(PlaybackSpeed::resolve($conversion))->toBe(4.0);
});

it('chains atempo steps that stay between 0.5 and 2', function (float $speed, string $chain): void {
    expect(PlaybackSpeed::atempoChain($speed))->toBe($chain);
})->with([
    [1.2, 'atempo=1.2'],
    [0.5, 'atempo=0.5'],
    [3.0, 'atempo=2,atempo=1.5'],
    [4.0, 'atempo=2,atempo=2'],
]);

it('adds setpts and atempo filters', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Manual, 'playback_speed' => 1.5]);

    $videoFilter = null;
    $audioFilter = null;

    $media = Mockery::mock(MediaOpener::class);
    $media->shouldReceive('addFilter')->twice()->andReturnUsing(function ($arg) use (&$videoFilter, &$audioFilter, $media) {
        if (is_callable($arg)) {
            $filters = Mockery::mock(VideoFilters::class);
            $filters->shouldReceive('custom')->once()->andReturnUsing(function (string $expr) use (&$videoFilter, $filters) {
                $videoFilter = $expr;

                return $filters;
            });
            $arg($filters);
        } else {
            $audioFilter = $arg;
        }

        return $media;
    });

    (new PlaybackSpeedFilterOperation($conversion))->applyToMedia($media);

    expect($videoFilter)->toBe('setpts=PTS/1.5')
        ->and($audioFilter)->toBe(['-af', 'atempo=1.5']);
});

it('leaves the audio filter out when the audio is removed', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Manual, 'playback_speed' => 2.0, 'audio' => false]);

    $media = Mockery::mock(MediaOpener::class);
    $media->shouldReceive('addFilter')->once()->with(Mockery::type('callable'))->andReturnSelf();

    (new PlaybackSpeedFilterOperation($conversion))->applyToMedia($media);
});

it('adds nothing at normal speed', function (): void {
    $media = Mockery::mock(MediaOpener::class);
    $media->shouldNotReceive('addFilter');

    (new PlaybackSpeedFilterOperation(speedConversion([])))->applyToMedia($media);
});

it('scales the trim to the sped-up output timeline', function (): void {
    Storage::fake('conversions');

    $probe = Mockery::mock(FFProbe::class);
    $probe->shouldReceive('format')->andReturn(new Format(['duration' => '1200.0']));
    app()->instance(FFProbe::class, $probe);

    $conversion = speedConversion([
        'speed_mode' => SpeedMode::Manual,
        'playback_speed' => 2.0,
        'trim_start' => 60,
        'trim_end' => 780,
    ]);

    $clip = null;
    $media = Mockery::mock(MediaOpener::class);
    $media->shouldReceive('addFilter')->once()->andReturnUsing(function (ClipFilter $filter) use (&$clip, $media) {
        $clip = $filter;

        return $media;
    });

    (new TrimFilterOperation($conversion))->applyToMedia($media);

    // -ss and -t act on the output, where source second 60 is second 30.
    expect((string) $clip->getStart())->toBe('00:00:30.00')
        ->and((string) $clip->getDuration())->toBe('00:06:00.00');
});

it('applies the speed inside the segment filter graph', function (): void {
    $conversion = speedConversion([
        'speed_mode' => SpeedMode::Manual,
        'playback_speed' => 1.25,
        'segments' => [['start' => 0, 'duration' => 10], ['start' => 20, 'duration' => 5]],
    ]);

    $added = [];
    $media = Mockery::mock(MediaOpener::class);
    $media->shouldReceive('addFilter')->andReturnUsing(function ($arg) use (&$added, $media) {
        $added[] = $arg;

        return $media;
    });

    (new MultiSegmentTrimOperation($conversion, $conversion->segments))->applyToMedia($media);

    $graph = $added[0][1];

    expect($graph)->toContain('[concata]atempo=1.25[outa]')
        ->toContain('[concatv]setpts=PTS/1.25[spedv]')
        ->toContain('[spedv]copy[outv]');
});

it('rescales soft subtitles along with the video', function (): void {
    $params = (new H264FormatWithSubs(QualityTier::FULL_HD, '/abs/clip.srt', 2.0))->getExtraParams();

    $index = array_search('-itsscale', $params, true);

    expect($index)->not->toBeFalse()
        ->and($params[$index + 1])->toBe('0.5')
        ->and($params[$index + 2])->toBe('-i')
        ->and($params[$index + 3])->toBe('/abs/clip.srt');
});

it('does not rescale soft subtitles at normal speed', function (): void {
    $params = (new H264FormatWithSubs(QualityTier::FULL_HD, '/abs/clip.srt'))->getExtraParams();

    expect($params)->not->toContain('-itsscale');
});

it('fits into a target duration the user picked', function (): void {
    // 12 minutes into 5 minutes.
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'target_duration' => 300, 'metadata' => ['duration' => 720]]);

    expect(PlaybackSpeed::resolve($conversion))->toBe(2.4);
});

it('never fits into more than the maximum duration', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'target_duration' => 1200, 'metadata' => ['duration' => 900]]);

    expect(PlaybackSpeed::targetDuration($conversion))->toBe(600.0)
        ->and(PlaybackSpeed::resolve($conversion))->toBe(1.5);
});

it('sets the output length when nothing is trimmed', function (): void {
    $conversion = speedConversion(['speed_mode' => SpeedMode::Fit, 'metadata' => ['duration' => 720]]);

    $clip = null;
    $media = Mockery::mock(MediaOpener::class);
    $media->shouldReceive('addFilter')->times(3)->andReturnUsing(function ($arg) use (&$clip, $media) {
        if ($arg instanceof ClipFilter) {
            $clip = $arg;
        }

        return $media;
    });

    (new PlaybackSpeedFilterOperation($conversion))->applyToMedia($media);

    // The progress listener reads the length from the clip filter.
    expect((string) $clip->getStart())->toBe('00:00:00.00')
        ->and((string) $clip->getDuration())->toBe('00:10:00.00');
});

it('sets the output length for a trim with only a start', function (): void {
    Storage::fake('conversions');

    $probe = Mockery::mock(FFProbe::class);
    $probe->shouldReceive('format')->andReturn(new Format(['duration' => '720.0']));
    app()->instance(FFProbe::class, $probe);

    $conversion = speedConversion([
        'speed_mode' => SpeedMode::Manual,
        'playback_speed' => 2.0,
        'trim_start' => 120,
    ]);

    $clip = null;
    $media = Mockery::mock(MediaOpener::class);
    $media->shouldReceive('addFilter')->once()->andReturnUsing(function (ClipFilter $filter) use (&$clip, $media) {
        $clip = $filter;

        return $media;
    });

    (new TrimFilterOperation($conversion))->applyToMedia($media);

    expect((string) $clip->getStart())->toBe('00:01:00.00')
        ->and((string) $clip->getDuration())->toBe('00:05:00.00');
});

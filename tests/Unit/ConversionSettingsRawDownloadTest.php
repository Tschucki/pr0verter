<?php

declare(strict_types=1);

use App\Conversion\ConversionSettings;
use App\Enums\SpeedMode;
use App\Enums\SubtitleMode;

it('drops every media operation setting when rawDownload is enabled', function (): void {
    $settings = ConversionSettings::fromRequest([
        'rawDownload' => true,
        'audio' => false,
        'audioQuality' => 0.5,
        'trimStart' => '10',
        'trimEnd' => '20',
        'maxSize' => 200,
        'autoCrop' => true,
        'watermark' => true,
        'interpolation' => true,
        'segments' => [['start' => 0, 'duration' => 5]],
        'audio_only' => true,
        'subtitleMode' => 'burn',
    ]);

    expect($settings)
        ->rawDownload->toBeTrue()
        ->audio->toBeTrue()
        ->audioQuality->toBe(1.0)
        ->trimStart->toBeNull()
        ->trimEnd->toBeNull()
        ->maxSize->toBeNull()
        ->autoCrop->toBeFalse()
        ->watermark->toBeFalse()
        ->interpolation->toBeFalse()
        ->segments->toBe([])
        ->audio_only->toBeFalse()
        ->subtitleMode->toBe(SubtitleMode::None);
});

it('keeps the regular settings untouched when rawDownload is disabled', function (): void {
    $settings = ConversionSettings::fromRequest([
        'rawDownload' => false,
        'audio' => true,
        'audioQuality' => 0.5,
        'maxSize' => 200,
        'watermark' => true,
    ]);

    expect($settings)
        ->rawDownload->toBeFalse()
        ->audioQuality->toBe(0.5)
        ->maxSize->toBe(200)
        ->watermark->toBeTrue();
});

it('drops the playback speed for raw downloads and audio only', function (array $flag): void {
    $settings = ConversionSettings::fromRequest([
        ...$flag,
        'speedMode' => 'manual',
        'playbackSpeed' => 2.0,
    ]);

    expect($settings)
        ->speedMode->toBe(SpeedMode::None)
        ->playbackSpeed->toBeNull();
})->with([
    'raw download' => [['rawDownload' => true]],
    'audio only' => [['audio_only' => true]],
]);

it('keeps the manual factor only in manual mode', function (): void {
    $manual = ConversionSettings::fromRequest(['speedMode' => 'manual', 'playbackSpeed' => '1.25']);
    $fit = ConversionSettings::fromRequest(['speedMode' => 'fit', 'playbackSpeed' => 2.0]);

    expect($manual->toArray())
        ->speed_mode->toBe('manual')
        ->playback_speed->toBe(1.25)
        ->and($fit->toArray())
        ->speed_mode->toBe('fit')
        ->playback_speed->toBeNull();
});

it('reads the target duration of the fit mode', function (string $input, int $seconds): void {
    $settings = ConversionSettings::fromRequest(['speedMode' => 'fit', 'targetDuration' => $input]);

    expect($settings->targetDuration)->toBe($seconds);
})->with([
    'colon notation' => ['5:00', 300],
    'seconds' => ['90', 90],
]);

it('drops the target duration outside the fit mode', function (): void {
    $settings = ConversionSettings::fromRequest(['speedMode' => 'manual', 'playbackSpeed' => 1.5, 'targetDuration' => '5:00']);

    expect($settings->targetDuration)->toBeNull();
});

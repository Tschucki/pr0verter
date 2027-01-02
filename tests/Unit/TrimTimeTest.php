<?php

declare(strict_types=1);

use App\Conversion\ConversionSettings;

it('reads trim times', function (string|int|float|null $input, ?float $seconds): void {
    expect(ConversionSettings::parsePreciseTime($input))->toBe($seconds);
})->with([
    ['111', 111.0],
    ['1:51', 111.0],
    ['0:01:51', 111.0],
    ['1:51,5', 111.5],
    ['1:51.5', 111.5],
    ['0:01:51.25', 111.25],
    // No colon, no fraction: these always meant minutes and seconds.
    ['1.51', 111.0],
    ['1,51', 111.0],
    [111.5, 111.5],
    [111, 111.0],
    ['', null],
    [null, null],
    ['abc', null],
    ['1:75', null],
]);

it('keeps the trim but drops the segments of an audio-only export', function (): void {
    $settings = new ConversionSettings([
        'audioOnly' => true,
        'trimStart' => '0:10,5',
        'trimEnd' => '0:20',
        'segments' => [['start' => 1, 'duration' => 2]],
    ]);

    expect($settings->trimStart)->toBe(10.5)
        ->and($settings->trimEnd)->toBe(20.0)
        ->and($settings->segments)->toBe([]);
});

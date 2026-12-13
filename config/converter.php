<?php

declare(strict_types=1);

return [
    'default_operations' => [
        App\Conversion\MediaOperations\RemoveExifDataFilterOperation::class,
    ],
    'default_format_operations' => [

    ],
    'binaries' => [
        'ffmpeg' => config('laravel-ffmpeg.ffmpeg.binaries'),
        'ffprobe' => config('laravel-ffmpeg.ffprobe.binaries'),
        'yt-dlp' => env('YT_DLP_PATH', 'yt-dlp'),
    ],
    'download' => [
        // Maximum runtime of a yt-dlp download in seconds.
        'timeout' => (int) env('DOWNLOAD_TIMEOUT', 600),
    ],
    'playback_speed' => [
        // Length in seconds that "fit" speeds a longer video up to.
        'max_duration' => (int) env('PLAYBACK_SPEED_MAX_DURATION', 600),
        // Slowest and fastest factor, for manual input and for "fit".
        'min' => 0.5,
        'max' => 4.0,
    ],
    'cookies' => [
        'file' => storage_path('app/youtube-cookie/cookies.txt'),
    ],
];

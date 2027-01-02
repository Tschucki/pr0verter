<?php

declare(strict_types=1);
use App\Conversion\MediaOperations\RemoveExifDataFilterOperation;

return [
    'default_operations' => [
        RemoveExifDataFilterOperation::class,
    ],
    'default_format_operations' => [

    ],
    'binaries' => [
        'ffmpeg' => config('laravel-ffmpeg.ffmpeg.binaries'),
        'ffprobe' => config('laravel-ffmpeg.ffprobe.binaries'),
        'yt-dlp' => env('YT_DLP_PATH', 'yt-dlp'),
    ],
    'upload' => [
        // Largest accepted upload in megabytes. PHP's upload_max_filesize and
        // nginx's client_max_body_size must allow at least this much.
        'max_size_mb' => (int) env('UPLOAD_MAX_SIZE_MB', 2048),
    ],
    /*
     * Demuxers FFmpeg may use on a source file, matched against the probed
     * format name. Everything else (HLS and DASH playlists, concat lists,
     * SDP, image sequences, text formats) can make FFmpeg open further files
     * or network addresses, so such sources are rejected before any FFmpeg
     * or FFprobe call that is not restricted to this list.
     */
    'allowed_formats' => [
        // Video containers
        'mov', 'mp4', 'matroska', 'webm', 'avi', 'flv', 'mpegts', 'mpeg', 'asf', 'ogg', 'm4v',
        // Audio
        'mp3', 'wav', 'flac', 'aac', 'm4a', 'aiff',
    ],
    'download' => [
        // Maximum runtime of a yt-dlp download in seconds.
        'timeout' => (int) env('DOWNLOAD_TIMEOUT', 600),
        // Largest file yt-dlp downloads, in its own notation (e.g. 500M, 2G).
        'max_filesize' => env('DOWNLOAD_MAX_FILESIZE', '2G'),
        // Ports a download URL may use. Other ports mostly lead to services
        // that are not meant to be reached from the outside.
        'allowed_ports' => [80, 443],
        // Sends yt-dlp through a local proxy that refuses private addresses,
        // also after redirects. Only switch it off to rule it out as a cause.
        'guard_network' => (bool) env('DOWNLOAD_GUARD_NETWORK', true),
        // yt-dlp runs with --ignore-config, so a server-side config file (JS
        // runtime for YouTube, impersonation, ...) is only read when passed
        // here. Skipped when the file does not exist.
        'yt_dlp_config' => env('YT_DLP_CONFIG', storage_path('app/yt-dlp/yt-dlp.conf')),
    ],
    // Small copy of a linked video for the trim preview.
    'preview' => [
        'timeout' => (int) env('PREVIEW_TIMEOUT', 180),
        'max_filesize' => env('PREVIEW_MAX_FILESIZE', '300M'),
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

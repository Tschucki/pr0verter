<?php

declare(strict_types=1);

namespace App\Services;

use JsonException;
use Symfony\Component\Process\Process;

/**
 * Decides whether FFmpeg may process a file at all.
 *
 * FFmpeg picks its demuxer from the file content. Playlists (HLS, DASH),
 * concat lists, SDP descriptions and image sequences make it open further
 * local files or network addresses, so a crafted upload or download could
 * read server files into the output video or reach internal services. The
 * probe here runs with FFmpeg's own whitelists, so such a file is rejected
 * before any other FFmpeg or FFprobe call touches it.
 */
class MediaGuard
{
    private const PROBE_TIMEOUT_SECONDS = 60;

    /**
     * True when the file is a video or audio file in one of the allowed
     * container formats and has at least one video or audio stream.
     */
    public function isAllowedMedia(string $path): bool
    {
        if (! is_file($path) || ! is_readable($path)) {
            return false;
        }

        $process = new Process([
            // converter.binaries.ffprobe is read before laravel-ffmpeg is loaded and stays null.
            (string) config('laravel-ffmpeg.ffprobe.binaries'),
            '-v', 'error',
            ...$this->inputOptions(),
            '-show_entries', 'format=format_name:stream=codec_type',
            '-of', 'json',
            $path,
        ]);
        $process->setTimeout(self::PROBE_TIMEOUT_SECONDS);
        $process->run();

        if (! $process->isSuccessful()) {
            return false;
        }

        try {
            $result = json_decode($process->getOutput(), true, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return false;
        }

        $formatName = $result['format']['format_name'] ?? null;

        if (! is_string($formatName) || ! $this->isAllowedFormatName($formatName)) {
            return false;
        }

        foreach ($result['streams'] ?? [] as $stream) {
            if (in_array($stream['codec_type'] ?? null, ['video', 'audio'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Options to put before an FFmpeg or FFprobe "-i": only local files and
     * only the allowed demuxers, for the input and anything it would open.
     *
     * @return list<string>
     */
    public function inputOptions(): array
    {
        return [
            '-protocol_whitelist', 'file',
            '-format_whitelist', implode(',', $this->allowedFormats()),
        ];
    }

    /**
     * FFprobe reports a demuxer by all its names ("mov,mp4,m4a,3gp,3g2,mj2"),
     * so one allowed name is enough.
     */
    public function isAllowedFormatName(string $formatName): bool
    {
        $names = array_map('trim', explode(',', $formatName));

        return array_intersect($names, $this->allowedFormats()) !== [];
    }

    /**
     * @return list<string>
     */
    private function allowedFormats(): array
    {
        return array_values(array_filter(
            (array) config('converter.allowed_formats'),
            static fn (mixed $format): bool => is_string($format) && preg_match('/^[a-z0-9_]+$/', $format) === 1,
        ));
    }
}

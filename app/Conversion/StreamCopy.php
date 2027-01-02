<?php

declare(strict_types=1);

namespace App\Conversion;

use App\Conversion\MediaOperations\FramerateLimitFilterOperation;
use App\Enums\AudioCodec;
use App\Enums\SubtitleMode;
use App\Enums\VideoCodec;
use App\Models\Conversion;
use App\Services\MediaGuard;
use App\ValueObjects\VideoMetadata;
use Symfony\Component\Process\Process;

/**
 * Writes the output by copying the encoded streams instead of encoding them
 * again: done in seconds and without quality loss. Only metadata, chapters and
 * extra streams (GPS tracks, cover images) are left out.
 */
class StreamCopy
{
    private const TIMEOUT_SECONDS = 300;

    private const SOURCE_EXTENSIONS = ['mp4', 'm4v', 'mov', 'mkv'];

    private const MAX_WIDTH = 1920;

    private const MAX_SHORT_EDGE = 1080;

    private const MAX_SAMPLE_RATE = 48000;

    public function __construct(private readonly MediaGuard $mediaGuard) {}

    /**
     * True when encoding would change nothing the user asked for: the source
     * already is what the encoder would produce (8-bit H.264 with AAC or MP3,
     * within all limits) and no setting touches picture, sound or length.
     */
    public static function isSufficient(Conversion $conversion, VideoMetadata $metadata, int $sourceSize): bool
    {
        // Other containers (AVI, MPEG-TS) store timestamps in ways that do not
        // always survive a plain copy.
        $extension = strtolower(pathinfo($conversion->file->filename, PATHINFO_EXTENSION));

        return in_array($extension, self::SOURCE_EXTENSIONS, true)
            && self::sourceFits($metadata, $conversion->audio !== false)
            && ! self::changesContent($conversion, $metadata)
            && ($conversion->max_size === null || $sourceSize <= $conversion->max_size * 1024 * 1024);
    }

    /**
     * Without its sound when $withAudio is false.
     */
    public function copyToMp4(string $source, string $target, bool $withAudio): void
    {
        $this->run([
            ...$this->mediaGuard->inputOptions(),
            '-i', $source,
            '-map', '0:V:0',
            ...($withAudio ? ['-map', '0:a:0?'] : []),
            '-c', 'copy',
            '-movflags', '+faststart',
            '-f', 'mp4',
        ], $target);
    }

    /**
     * Cuts at MP3 frames, which are about 26 milliseconds long.
     */
    public function cutMp3(string $source, string $target, float $start, float $duration): void
    {
        $this->run([
            ...$this->mediaGuard->inputOptions(),
            '-ss', PlaybackSpeed::format($start),
            '-t', PlaybackSpeed::format($duration),
            '-i', $source,
            '-map', '0:a:0',
            '-c', 'copy',
            '-f', 'mp3',
        ], $target);
    }

    private static function sourceFits(VideoMetadata $metadata, bool $keepsAudio): bool
    {
        $audioFits = ! $keepsAudio
            || ! $metadata->hasAudio
            || (in_array($metadata->audioCodec, [AudioCodec::AAC, AudioCodec::MP3], true)
                && ($metadata->audioSampleRate ?? 0) <= self::MAX_SAMPLE_RATE);

        return $audioFits
            && $metadata->videoCodec === VideoCodec::H264
            && $metadata->pixelFormat === 'yuv420p'
            && ! $metadata->hasDisplayRotation
            && $metadata->width <= self::MAX_WIDTH
            && min($metadata->width, $metadata->height) <= self::MAX_SHORT_EDGE
            && $metadata->framerate >= FramerateLimitFilterOperation::MIN_FPS
            && $metadata->framerate <= FramerateLimitFilterOperation::MAX_FPS;
    }

    private static function changesContent(Conversion $conversion, VideoMetadata $metadata): bool
    {
        return ($conversion->audio !== false && (float) $conversion->audio_quality !== 1.0)
            || $conversion->watermark
            || $conversion->auto_crop
            || $conversion->interpolation
            || $conversion->trim_start
            || $conversion->trim_end
            || ! empty($conversion->segments)
            || ($conversion->subtitle_path !== null && $conversion->subtitle_mode !== SubtitleMode::None)
            || PlaybackSpeed::resolve($conversion, $metadata->duration) !== 1.0;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function run(array $arguments, string $target): void
    {
        $process = new Process([
            (string) config('laravel-ffmpeg.ffmpeg.binaries'),
            '-y', '-nostdin', '-v', 'error',
            ...$arguments,
            '-map_metadata', '-1',
            '-map_chapters', '-1',
            $target,
        ]);
        $process->setTimeout(self::TIMEOUT_SECONDS);
        $process->mustRun();
    }
}

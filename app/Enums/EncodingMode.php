<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * What the encoder should favour. Not to be confused with SpeedMode, which
 * changes how fast the video plays.
 */
enum EncodingMode: string
{
    case Fast = 'fast';
    case Best = 'best';

    /**
     * Settings for x264. A lower CRF means better quality.
     *
     * Measured with VMAF on AV1, VP9 and H.264 sources against the former
     * encoding (two passes at the source's bitrate). The fast mode beats it on
     * ordinary web videos. Sources with a high bitrate have more detail to
     * lose, so they get a slower preset and more bits.
     *
     * PHP-FFMpeg appends its own "-refs 6 -subq 7 -trellis 1" to every video
     * command, which overrides the preset. The overrides go behind them.
     *
     * @param  bool  $isLongVideo  The best mode would run into the job's
     *                             timeout. The medium preset takes half the
     *                             time; the CRF keeps the quality and the file
     *                             gets slightly larger.
     * @return array{preset: string, crf: int, overrides: list<string>}
     */
    public function encoderSettings(bool $detailedSource, bool $isLongVideo = false): array
    {
        return match (true) {
            $this === self::Best && $isLongVideo => [
                'preset' => 'medium',
                'crf' => 14,
                'overrides' => ['-refs', '3'],
            ],
            $this === self::Best => [
                'preset' => 'slow',
                'crf' => 14,
                'overrides' => ['-refs', '4', '-subq', '8', '-trellis', '2'],
            ],
            $detailedSource => [
                'preset' => 'faster',
                'crf' => 14,
                'overrides' => ['-refs', '2', '-subq', '4'],
            ],
            default => [
                'preset' => 'veryfast',
                'crf' => 18,
                'overrides' => ['-refs', '1', '-subq', '2', '-trellis', '0'],
            ],
        };
    }

    /**
     * Keeps noisy sources from growing without bounds, as a multiple of the
     * bitrate the quality tier is meant for.
     */
    public function bitrateHeadroom(): float
    {
        return match ($this) {
            self::Fast => 1.5,
            self::Best => 3.0,
        };
    }

    /**
     * From this multiple of the source's bitrate on, constant quality looks at
     * least as good as two passes that spend the whole size limit.
     */
    public function sufficientBitrateFactor(): float
    {
        return match ($this) {
            self::Fast => 2.0,
            self::Best => 3.0,
        };
    }

    /**
     * Sort order for yt-dlp, null for its own (highest resolution first).
     *
     * The output is 1080p H.264 at most, so a source that already is just
     * gets copied instead of encoded.
     *
     * @return list<non-empty-string>|null
     */
    public function downloadSort(): ?array
    {
        return match ($this) {
            self::Fast => ['res:1080', 'fps:60', 'vcodec:h264', 'acodec:aac'],
            self::Best => null,
        };
    }
}

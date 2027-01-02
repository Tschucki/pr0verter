<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFormatOperation;
use App\Conversion\Formats\H264Format;
use App\Conversion\PlaybackSpeed;
use App\Enums\EncodingMode;
use App\Enums\QualityTier;
use App\Models\Conversion;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\Format\Audio\DefaultAudio;
use FFMpeg\Format\Video\DefaultVideo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MaxSizeOperation implements MediaFormatOperation
{
    private const CONTAINER_OVERHEAD = 0.03;

    private const MIN_VIDEO_KBPS = 100;

    private const BUFFER_SECONDS = 2;

    /** What H.264 level 4.1 allows. */
    private const MAX_LEVEL_KBPS = 50000;

    /**
     * About eleven minutes of Full HD at 30 frames per second. The server needs
     * up to ten minutes for that with the best settings; the job may take 20.
     */
    private const LONG_VIDEO_PIXELS = 40_000_000_000;

    public Conversion $conversion;

    private Format $format;

    private ?float $currentAudioBitrate = null;

    private ?float $currentVideoBitrate = null;

    private bool $hasAudioStream = false;

    public function __construct(Conversion $conversion)
    {
        $this->conversion = $conversion;
        $this->prepareData();
    }

    public function applyToFormat(DefaultAudio $format): DefaultAudio
    {
        // Bitrate targeting and two-pass only exist on video formats.
        if (! $format instanceof DefaultVideo) {
            return $format;
        }

        $duration = $this->actualDuration();

        if ($duration <= 0) {
            return $format;
        }

        $sourceKbps = $this->sourceVideoBitrateKbps($format);
        $budgetKbps = $this->videoBudgetKbps($format, $duration);

        if ($format instanceof H264Format) {
            $tierKbps = $format->getQualityTier()->getH264MaxBitrate();
            $ceilingKbps = min(self::MAX_LEVEL_KBPS, max(
                $tierKbps * $format->getEncodingMode()->bitrateHeadroom(),
                ($sourceKbps ?? 0) * 2,
            ));

            $sufficientKbps = $sourceKbps !== null
                ? min($ceilingKbps, $sourceKbps * $format->getEncodingMode()->sufficientBitrateFactor())
                : $ceilingKbps;

            $format->setLongVideo($this->outputPixels($duration) > self::LONG_VIDEO_PIXELS);

            if ($budgetKbps === null || $budgetKbps >= $sufficientKbps) {
                // The buffer may be spent on top of the bitrate, so both
                // together have to fit into what the limit leaves.
                $maxKbps = $budgetKbps === null
                    ? $ceilingKbps
                    : min($ceilingKbps, $budgetKbps * $duration / ($duration + self::BUFFER_SECONDS));

                $format->useConstantQuality(
                    max(1, (int) $maxKbps),
                    max(1, (int) ($maxKbps * self::BUFFER_SECONDS)),
                    // The output is Full HD at most, also for larger sources.
                    detailedSource: $sourceKbps >= min($tierKbps, QualityTier::FULL_HD->getH264MaxBitrate()) / 2,
                );

                return $format;
            }
        }

        if ($budgetKbps === null) {
            return $format;
        }

        // The size is an upper limit, not a target: a bitrate above the
        // source's mostly makes the file bigger. The best quality mode takes
        // it anyway, as H.264 needs more bits than AV1 or VP9.
        $keepsSourceBitrate = ! $format instanceof H264Format
            || $format->getEncodingMode() !== EncodingMode::Best;

        $videoKbps = $sourceKbps !== null && $keepsSourceBitrate
            ? min($budgetKbps, $sourceKbps)
            : $budgetKbps;

        // A source with a near-zero bitrate (still image, broken metadata) would
        // round down to 0, which FFMpeg rejects as "Wrong kiloBitrate value".
        $kiloBitRate = max(1, (int) round($videoKbps));

        Log::info('Bitrate calculation', [
            'conversion_id' => $this->conversion->id,
            'max_size_mb' => $this->conversion->max_size,
            'duration_seconds' => $duration,
            'video_bitrate_kbps' => $kiloBitRate,
        ]);

        if ($format instanceof H264Format) {
            $format->useTargetBitrate($kiloBitRate);
        } else {
            $format->setKiloBitrate($kiloBitRate);
        }

        return $format;
    }

    /**
     * What the size limit leaves for the picture, null without a limit.
     */
    private function videoBudgetKbps(DefaultVideo $format, float $duration): ?float
    {
        if (! $this->conversion->max_size) {
            return null;
        }

        $audioKbps = 0;
        if ($this->conversion->audio && $this->hasAudioStream) {
            // Without a known source bitrate the audio quality setting is not
            // applied, so the encoder keeps the bitrate the format came with.
            $audioKbps = $this->currentAudioBitrate !== null
                ? ($this->currentAudioBitrate / 1000) * $this->conversion->audio_quality
                : $format->getAudioKiloBitrate();
        }

        $usableSize = $this->conversion->max_size * (1 - self::CONTAINER_OVERHEAD);

        return max(self::MIN_VIDEO_KBPS, ($usableSize * 8192) / $duration - $audioKbps);
    }

    private function prepareData(): void
    {
        $probe = app(FFProbe::class);
        $this->format = $probe->format(Storage::disk($this->conversion->file->disk)->path($this->conversion->file->filename));

        $streams = $probe->streams(Storage::disk($this->conversion->file->disk)->path($this->conversion->file->filename));
        foreach ($streams as $stream) {
            $isCoverImage = (int) ($stream->get('disposition', [])['attached_pic'] ?? 0) === 1;

            if ($stream->get('codec_type') === 'audio') {
                $this->hasAudioStream = true;
                $this->currentAudioBitrate ??= $this->positiveBitrate($stream->get('bit_rate'));
            }
            if ($stream->get('codec_type') === 'video' && ! $isCoverImage) {
                $this->currentVideoBitrate ??= $this->positiveBitrate($stream->get('bit_rate'));
            }
        }
    }

    private function positiveBitrate(mixed $bitrate): ?float
    {
        return is_numeric($bitrate) && $bitrate > 0 ? (float) $bitrate : null;
    }

    /**
     * Matroska and WebM store no bitrate per stream, so FFprobe reports none
     * for them. The container's overall bitrate minus the audio share stands
     * in for it then.
     */
    private function sourceVideoBitrateKbps(DefaultVideo $format): ?float
    {
        if ($this->currentVideoBitrate !== null) {
            return $this->currentVideoBitrate / 1000;
        }

        $totalBitrate = $this->positiveBitrate($this->format->get('bit_rate'));

        if ($totalBitrate === null) {
            return null;
        }

        $totalKbps = $totalBitrate / 1000;

        $audioKbps = 0;
        if ($this->hasAudioStream) {
            $audioKbps = $this->currentAudioBitrate !== null
                ? $this->currentAudioBitrate / 1000
                : $format->getAudioKiloBitrate();
        }

        $videoKbps = $totalKbps - $audioKbps;

        return $videoKbps > 0 ? $videoKbps : $totalKbps;
    }

    /**
     * How many pixels have to be encoded in total.
     */
    private function outputPixels(float $duration): float
    {
        $metadata = $this->conversion->metadata ?? [];
        $width = (int) ($metadata['width'] ?? 0);
        $scale = $width > 0 ? min(1, 1920 / $width) : 1;
        $framerate = $this->conversion->interpolation
            ? FramerateLimitFilterOperation::MAX_FPS
            : min(FramerateLimitFilterOperation::MAX_FPS, (float) ($metadata['framerate'] ?? 30));

        return $width * $scale * (int) ($metadata['height'] ?? 0) * $scale * $framerate * $duration;
    }

    /**
     * Length of the output: the selected part of the source (trim or
     * segments) at the chosen playback speed. A slowed-down video runs longer
     * and needs a lower bitrate to stay within the limit.
     */
    private function actualDuration(): float
    {
        return PlaybackSpeed::outputDuration($this->conversion, (float) $this->format->get('duration'));
    }
}

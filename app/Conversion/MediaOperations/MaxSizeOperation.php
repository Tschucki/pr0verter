<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFormatOperation;
use App\Conversion\Formats\H264Format;
use App\Conversion\PlaybackSpeed;
use App\Models\Conversion;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\Format\Audio\DefaultAudio;
use FFMpeg\Format\Video\DefaultVideo;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class MaxSizeOperation implements MediaFormatOperation
{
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

        $containerOverheadPercent = 0.03;
        $maxSizeInMB = $this->conversion->max_size;
        $usableSize = $maxSizeInMB * (1 - $containerOverheadPercent);

        $duration = $this->actualDuration();

        if ($duration <= 0) {
            return $format;
        }

        $audioBitrateKbps = 0;
        if ($this->conversion->audio && $this->hasAudioStream) {
            // Without a known source bitrate the audio quality setting is not
            // applied, so the encoder keeps the bitrate the format came with.
            $audioBitrateKbps = $this->currentAudioBitrate !== null
                ? ($this->currentAudioBitrate / 1000) * $this->conversion->audio_quality
                : $format->getAudioKiloBitrate();
        }

        $totalBitrateKbps = ($usableSize * 8192) / $duration;

        $videoBitrateKbps = $totalBitrateKbps - $audioBitrateKbps;

        if ($videoBitrateKbps < 100) {
            $videoBitrateKbps = 100;
        }

        // The size is an upper limit, not a target: more bits than the source
        // has only make the file bigger, never better.
        $originalVideoBitrateKbps = $this->sourceVideoBitrateKbps($format);

        if ($originalVideoBitrateKbps !== null) {
            $videoBitrateKbps = min($videoBitrateKbps, $originalVideoBitrateKbps);
        } elseif ($format instanceof H264Format) {
            $videoBitrateKbps = min($videoBitrateKbps, $format->getQualityTier()->getH264MaxBitrate());
        }

        // A source with a near-zero bitrate (still image, broken metadata) would
        // round down to 0, which FFMpeg rejects as "Wrong kiloBitrate value".
        $kiloBitRate = max(1, (int) round($videoBitrateKbps));

        Log::info('Bitrate calculation', [
            'conversion_id' => $this->conversion->id,
            'max_size_mb' => $maxSizeInMB,
            'usable_size_mb' => $usableSize,
            'duration_seconds' => $duration,
            'total_bitrate_kbps' => $totalBitrateKbps,
            'audio_bitrate_kbps' => $audioBitrateKbps,
            'video_bitrate_kbps' => $kiloBitRate,
        ]);

        $format->setKiloBitrate($kiloBitRate);
        $format->setPasses(2);

        return $format;
    }

    private function prepareData(): void
    {
        $probe = app(FFProbe::class);
        $this->format = $probe->format(Storage::disk($this->conversion->file->disk)->path($this->conversion->file->filename));

        $streams = $probe->streams(Storage::disk($this->conversion->file->disk)->path($this->conversion->file->filename));
        foreach ($streams as $stream) {
            if ($stream->get('codec_type') === 'audio') {
                $this->hasAudioStream = true;
                $this->currentAudioBitrate = $this->positiveBitrate($stream->get('bit_rate'));
            }
            if ($stream->get('codec_type') === 'video') {
                $this->currentVideoBitrate = $this->positiveBitrate($stream->get('bit_rate'));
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
     * Length of the output: the selected part of the source (trim or
     * segments) at the chosen playback speed. A slowed-down video runs longer
     * and needs a lower bitrate to stay within the limit.
     */
    private function actualDuration(): float
    {
        return PlaybackSpeed::outputDuration($this->conversion, (float) $this->format->get('duration'));
    }
}

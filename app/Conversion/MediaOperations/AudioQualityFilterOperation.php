<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFormatOperation;
use App\Models\Conversion;
use FFMpeg\FFProbe;
use FFMpeg\Format\Audio\DefaultAudio;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class AudioQualityFilterOperation implements MediaFormatOperation
{
    private const MIN_KILO_BITRATE = 8;

    public Conversion $conversion;

    private ?int $currentBitrate;

    public function __construct(Conversion $conversion)
    {
        $this->conversion = $conversion;
        $this->prepareData();
    }

    public function applyToFormat(DefaultAudio $format): DefaultAudio
    {
        if ($this->conversion->audio === false || $this->currentBitrate === null) {
            return $format;
        }

        $maxQuality = $this->conversion->audio_quality;

        if ($maxQuality < 0 || $maxQuality > 1) {
            throw new RuntimeException('Invalid audio quality value. Must be between 0 and 1');
        }

        if ($maxQuality === 1) {
            return $format;
        }

        $audioBitrate = $this->conversion->audio ? $this->currentBitrate * $this->conversion->audio_quality : 0;
        // PHP-FFMpeg rejects 0, which a low bitrate at a low setting rounds to.
        $audioBitrateInKiloBits = max(self::MIN_KILO_BITRATE, (int) floor($audioBitrate / 1024));

        $format->setAudioKiloBitrate($audioBitrateInKiloBits);

        return $format;
    }

    private function prepareData(): void
    {
        $probe = app(FFProbe::class);
        $this->currentBitrate = null;
        $streams = $probe->streams(Storage::disk($this->conversion->file->disk)->path($this->conversion->file->filename));
        foreach ($streams as $stream) {
            if ($stream->get('codec_type') === 'audio') {
                $this->currentBitrate = $stream->get('bit_rate');
                break;
            }
        }
    }
}

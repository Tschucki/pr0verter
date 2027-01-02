<?php

declare(strict_types=1);

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFormatOperation;
use App\Conversion\Formats\H264Format;
use App\Conversion\Formats\H264FormatWithSubs;
use App\Conversion\PlaybackSpeed;
use App\Conversion\SegmentedSubtitles;
use App\Models\Conversion;
use FFMpeg\Format\Audio\DefaultAudio;

final class EmbedSubtitlesFormatOperation implements MediaFormatOperation
{
    public function __construct(private readonly Conversion $conversion) {}

    public function applyToFormat(DefaultAudio $format): DefaultAudio
    {
        if (! $format instanceof H264Format) {
            return $format;
        }

        return new H264FormatWithSubs(
            $format->getQualityTier(),
            SegmentedSubtitles::pathFor($this->conversion, PlaybackSpeed::resolve($this->conversion)),
            mapsStreams: empty($this->conversion->segments),
            encodingMode: $format->getEncodingMode(),
        );
    }
}

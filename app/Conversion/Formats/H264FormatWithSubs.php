<?php

declare(strict_types=1);

namespace App\Conversion\Formats;

use App\Conversion\PlaybackSpeed;
use App\Enums\QualityTier;

final class H264FormatWithSubs extends H264Format
{
    /**
     * @param  float  $playbackSpeed  Speed of the video, so the subtitle cues
     *                                move along with picture and sound.
     */
    public function __construct(
        QualityTier $qualityTier,
        private readonly string $subtitlePath,
        private readonly float $playbackSpeed = 1.0,
    ) {
        parent::__construct($qualityTier);
    }

    public function getExtraParams(): array
    {
        $subtitleInput = ['-i', $this->subtitlePath];

        if ($this->playbackSpeed !== 1.0) {
            $subtitleInput = ['-itsscale', PlaybackSpeed::format(1 / $this->playbackSpeed), ...$subtitleInput];
        }

        return array_merge(parent::getExtraParams(), $subtitleInput, [
            '-map', '0:v',
            '-map', '0:a?',
            '-map', '1:s',
            '-c:s', 'mov_text',
            '-metadata:s:s:0', 'language=ger',
        ]);
    }
}

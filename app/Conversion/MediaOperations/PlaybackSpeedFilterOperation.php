<?php

declare(strict_types=1);

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Models\Conversion;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\Filters\Video\ClipFilter;
use FFMpeg\Filters\Video\VideoFilters;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;

/**
 * Changes the playback speed of picture and sound. Has to run after burned-in
 * subtitles, which are timed by the source timestamps.
 */
final class PlaybackSpeedFilterOperation implements MediaFilterOperation
{
    public function __construct(private readonly Conversion $conversion) {}

    public function applyToMedia(MediaOpener $media): MediaOpener
    {
        // Segments use their own filter graph, MultiSegmentTrimOperation
        // applies the speed there.
        if (! empty($this->conversion->segments)) {
            return $media;
        }

        $speed = PlaybackSpeed::resolve($this->conversion);

        if ($speed === 1.0) {
            return $media;
        }

        $media->addFilter(function (VideoFilters $filters) use ($speed): void {
            $filters->custom('setpts=PTS/' . PlaybackSpeed::format($speed));
        });

        if ($this->conversion->audio !== false) {
            $media->addFilter(['-af', PlaybackSpeed::atempoChain($speed)]);
        }

        // Without a trim nothing tells FFmpeg the new length: the progress
        // listener would measure against the source and stall at 1/speed, and
        // padding could push the output past the target. TrimFilterOperation
        // sets it otherwise.
        // Same condition as Conversion::getMediaOperations() uses for the trim.
        if (! ($this->conversion->trim_start || $this->conversion->trim_end)) {
            $outputDuration = PlaybackSpeed::outputDuration($this->conversion, 0.0);

            if ($outputDuration > 0) {
                $media->addFilter(new ClipFilter(TimeCode::fromSeconds(0), TimeCode::fromSeconds(round($outputDuration, 2))));
            }
        }

        return $media;
    }
}

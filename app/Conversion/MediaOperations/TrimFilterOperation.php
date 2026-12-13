<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Models\Conversion;
use FFMpeg\Coordinate\TimeCode;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Format;
use FFMpeg\Filters\Video\ClipFilter;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;

class TrimFilterOperation implements MediaFilterOperation
{
    public Conversion $conversion;

    private Format $format;

    public function __construct(Conversion $conversion)
    {
        $this->conversion = $conversion;
        $this->prepareData();
    }

    public function prepareData(): void
    {
        $probe = app(FFProbe::class);

        $this->format = $probe->format(Storage::disk($this->conversion->file->disk)->path($this->conversion->file->filename));
    }

    public function applyToMedia(MediaOpener $media): MediaOpener
    {
        $startSeconds = $this->conversion->trim_start;
        $endSeconds = $this->conversion->trim_end;
        $videoDuration = (float) $this->format->get('duration');

        // -ss and -t are output options: FFmpeg applies them after the filters,
        // on the timeline the speed change has already compressed or stretched.
        $speed = PlaybackSpeed::resolve($this->conversion, $videoDuration);

        $start = $this->timeCode(($startSeconds ?? 0) / $speed);
        $duration = null;

        if ($endSeconds !== null) {
            $durationSeconds = $endSeconds - $startSeconds;

            if ($durationSeconds > $videoDuration - $startSeconds) {
                $durationSeconds = $videoDuration - $startSeconds;
            }

            $duration = $this->timeCode($durationSeconds / $speed);
        } elseif ($speed !== 1.0) {
            // The progress listener measures against the clip duration.
            $duration = $this->timeCode(PlaybackSpeed::outputDuration($this->conversion, $videoDuration));
        }

        $clipFilter = new ClipFilter($start, $duration);
        $media->addFilter($clipFilter);

        return $media;
    }

    /**
     * TimeCode keeps hundredths and would turn 4.996 into "00:00:04.100".
     */
    private function timeCode(float $seconds): TimeCode
    {
        return TimeCode::fromSeconds(round($seconds, 2));
    }
}

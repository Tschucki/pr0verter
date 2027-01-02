<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Conversion\SegmentedSubtitles;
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

    /**
     * Jumping to the start ("-ss" in front of the source) saves decoding
     * everything before it. It also resets the timestamps to 0, so subtitles
     * have to be moved along.
     *
     * @see SegmentedSubtitles::pathFor()
     */
    public static function seeksSource(Conversion $conversion): bool
    {
        return $conversion->trim_start > 0
            && $conversion->isSeekable()
            && empty($conversion->segments)
            && ! $conversion->audio_only;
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
        // Browser recordings carry no length, the analysis measures it then.
        $videoDuration = (float) ($this->conversion->metadata['duration'] ?? $this->format->get('duration'));

        if (self::seeksSource($this->conversion)) {
            // FFmpeg jumps to the start, so the timeline begins there.
            $media->addFilter(new ClipFilter(
                TimeCode::fromSeconds(0),
                $this->timeCode(PlaybackSpeed::outputDuration($this->conversion, $videoDuration)),
            ));

            return $media;
        }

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

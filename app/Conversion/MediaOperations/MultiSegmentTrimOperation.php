<?php

declare(strict_types=1);

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Enums\SubtitleMode;
use App\Models\Conversion;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;

/**
 * Joins several parts of the source. FFmpeg refuses simple filters next to a
 * filter graph, so everything that changes the picture has to happen in here.
 *
 * FFmpeg reads an input only forwards. A part that lies before the previous one
 * gets the source as another input; with a single input FFmpeg would hold the
 * decoded frames in memory until their turn comes, several gigabytes for a
 * minute of video.
 */
class MultiSegmentTrimOperation implements MediaFilterOperation
{
    /** From this many inputs on, each decoder gets fewer threads to save memory. */
    private const MANY_INPUTS = 4;

    public function __construct(public Conversion $conversion) {}

    /**
     * Everything that goes in front of the last "-i <source>", which
     * PHP-FFMpeg writes itself.
     *
     * @param  list<string>  $inputOptions  Needed in front of every input.
     * @return list<string>
     */
    public static function inputArguments(Conversion $conversion, string $sourcePath, array $inputOptions): array
    {
        $runs = self::runs($conversion);
        $arguments = [];

        foreach ($runs as $index => $run) {
            $start = self::inputStart($conversion, $run);

            $arguments = [
                ...$arguments,
                ...($index > 0 ? ['-i', $sourcePath] : []),
                ...$inputOptions,
                ...(count($runs) >= self::MANY_INPUTS ? ['-threads', '2'] : []),
                ...($start > 0 ? ['-ss', PlaybackSpeed::format($start)] : []),
            ];
        }

        return $arguments;
    }

    public function applyToMedia(MediaOpener $media): MediaOpener
    {
        $runs = self::runs($this->conversion);

        if ($runs === []) {
            return $media;
        }

        $hasAudio = $this->conversion->audio !== false && ($this->conversion->metadata['has_audio'] ?? true);
        // Joining needs a constant frame rate.
        $fps = 'fps=fps=' . PlaybackSpeed::format($this->framerate()) . ':start_time=0';
        // Embedded subtitles are the first input.
        $input = $this->hasSubtitles(SubtitleMode::Soft) ? 1 : 0;

        $graph = [];
        $parts = '';
        $count = 0;

        foreach ($runs as $run) {
            $labels = array_map(static fn (int $index): string => '[s' . ($count + $index) . ']', array_keys($run));
            $graph[] = "[{$input}:V:0]{$fps},split=" . count($run) . implode('', $labels);

            foreach ($run as $segment) {
                $start = PlaybackSpeed::format($segment['start'] - self::inputStart($this->conversion, $run));
                $range = "start={$start}"
                    . ($segment['duration'] !== null ? ':duration=' . PlaybackSpeed::format($segment['duration']) : '');

                $graph[] = "[s{$count}]trim={$range},setpts=PTS-{$start}/TB[v{$count}]";
                $parts .= "[v{$count}]";

                if ($hasAudio) {
                    $graph[] = "[{$input}:a:0]atrim={$range},asetpts=PTS-{$start}/TB,aresample=async=1:first_pts=0[a{$count}]";
                    $parts .= "[a{$count}]";
                }

                $count++;
            }

            $input++;
        }

        // Joined together, so a part with less sound than picture is filled
        // with silence instead of pulling the next part's sound forward.
        $graph[] = $parts . "concat=n={$count}:v=1:a=" . (int) $hasAudio . '[joined]' . ($hasAudio ? '[joineda]' : '');

        $speed = PlaybackSpeed::resolve($this->conversion);

        $pictureFilters = array_filter([
            $this->conversion->auto_crop ? (new AutoCropFilterOperation($this->conversion))->expression() : null,
            (new ShortEdgeScalingFilterOperation($this->conversion))->expression(),
            // Before the speed change, which moves the picture under the cues.
            $this->hasSubtitles(SubtitleMode::Burn) ? (new BurnSubtitlesFilterOperation($this->conversion))->expression() : null,
            $speed !== 1.0 ? 'setpts=PTS/' . PlaybackSpeed::format($speed) : null,
            $this->conversion->interpolation ? InterpolateFilterOperation::EXPRESSION : null,
        ]);

        $graph[] = '[joined]' . (implode(',', $pictureFilters) ?: 'null') . '[picture]';

        if ($this->conversion->watermark) {
            $watermarkPath = str_replace(':', '\\:', storage_path('app/watermarks/pr0gramm-logo.png'));

            $graph[] = "movie='{$watermarkPath}'[watermark]";
            $graph[] = '[picture][watermark]overlay=main_w*0.95-overlay_w:main_h*0.95-overlay_h[outv]';
        } else {
            $graph[] = '[picture]null[outv]';
        }

        if ($hasAudio) {
            $graph[] = '[joineda]' . ($speed !== 1.0 ? PlaybackSpeed::atempoChain($speed) : 'anull') . '[outa]';
        }

        $media->addFilter(['-filter_complex', implode(';', $graph)]);
        $media->addFilter(['-map', '[outv]']);

        if ($hasAudio) {
            $media->addFilter(['-map', '[outa]']);
        }

        if ($this->hasSubtitles(SubtitleMode::Soft)) {
            $media->addFilter(['-map', '0:s:0']);
        }

        return $media;
    }

    /**
     * The segments in their order, split wherever the next one starts before
     * the previous one has ended.
     *
     * @return list<non-empty-list<array{start: float, duration: float|null}>>
     */
    private static function runs(Conversion $conversion): array
    {
        $runs = [];
        $previousEnd = null;

        foreach ($conversion->playableSegments() as $segment) {
            if ($previousEnd === null || $segment['start'] < $previousEnd) {
                $runs[] = [];
            }

            $runs[array_key_last($runs)][] = $segment;
            $previousEnd = $segment['duration'] !== null ? $segment['start'] + $segment['duration'] : INF;
        }

        return $runs;
    }

    /**
     * Where FFmpeg starts to read the source for these segments.
     *
     * @param  non-empty-list<array{start: float, duration: float|null}>  $run
     */
    private static function inputStart(Conversion $conversion, array $run): float
    {
        return $conversion->isSeekable() ? $run[0]['start'] : 0.0;
    }

    private function hasSubtitles(SubtitleMode $mode): bool
    {
        return $this->conversion->subtitle_mode === $mode && $this->conversion->subtitle_path !== null;
    }

    private function framerate(): float
    {
        $framerate = (float) ($this->conversion->metadata['framerate'] ?? 0);

        return $framerate > 0
            ? max(FramerateLimitFilterOperation::MIN_FPS, min(FramerateLimitFilterOperation::MAX_FPS, $framerate))
            : 25.0;
    }
}

<?php

declare(strict_types=1);

namespace App\Conversion;

use App\Enums\SpeedMode;
use App\Models\Conversion;

/**
 * Resolves the playback speed of a conversion in one place, so the speed
 * filter, the trim, the segments and the size limit all agree on it.
 */
final class PlaybackSpeed
{
    /**
     * The effective factor: 1.0 keeps the speed, 2.0 plays twice as fast.
     *
     * "Fit" speeds up only what is longer than the target duration (the user's
     * choice, at most the maximum), and rounds up so the output lands just below
     * the target instead of a fraction above.
     */
    public static function resolve(Conversion $conversion, ?float $sourceDuration = null): float
    {
        $mode = $conversion->speed_mode ?? SpeedMode::None;

        if ($mode === SpeedMode::Manual) {
            $speed = (float) ($conversion->playback_speed ?? 1.0);

            return $speed > 0 ? self::clamp($speed) : 1.0;
        }

        if ($mode !== SpeedMode::Fit) {
            return 1.0;
        }

        // The analysed duration wins, so every consumer gets the same factor.
        $sourceDuration = isset($conversion->metadata['duration'])
            ? (float) $conversion->metadata['duration']
            : (float) ($sourceDuration ?? 0);
        $selectedDuration = self::selectedDuration($conversion, $sourceDuration);
        $targetDuration = self::targetDuration($conversion);

        if ($targetDuration <= 0 || $selectedDuration <= $targetDuration) {
            return 1.0;
        }

        return self::clamp(ceil($selectedDuration / $targetDuration * 1000) / 1000);
    }

    /**
     * Length of the output in seconds, after the speed change.
     */
    public static function outputDuration(Conversion $conversion, float $sourceDuration): float
    {
        if (isset($conversion->metadata['duration'])) {
            $sourceDuration = (float) $conversion->metadata['duration'];
        }

        return self::selectedDuration($conversion, $sourceDuration) / self::resolve($conversion, $sourceDuration);
    }

    public static function targetDuration(Conversion $conversion): float
    {
        $maxDuration = (float) config('converter.playback_speed.max_duration');
        $target = (float) ($conversion->target_duration ?? $maxDuration);

        return $target > 0 ? min($target, $maxDuration) : $maxDuration;
    }

    /**
     * Length of the part of the source that ends up in the output, before any
     * speed change: the segments, the trimmed range or the whole source.
     */
    public static function selectedDuration(Conversion $conversion, float $sourceDuration): float
    {
        $segments = $conversion->segments ?? [];

        if (! empty($segments)) {
            $total = 0.0;

            foreach ($segments as $segment) {
                $start = (float) ($segment['start'] ?? 0);
                $duration = isset($segment['duration'])
                    ? (float) $segment['duration']
                    : $sourceDuration - $start;

                $total += max(0.0, min($duration, $sourceDuration - $start));
            }

            return $total;
        }

        $start = (float) ($conversion->trim_start ?? 0);
        $end = $conversion->trim_end !== null
            ? min((float) $conversion->trim_end, $sourceDuration)
            : $sourceDuration;

        return max(0.0, $end - $start);
    }

    /**
     * FFmpeg's atempo blends samples only between 0.5 and 2.0 and skips some
     * above that, so larger factors are split into a chain of such steps.
     */
    public static function atempoChain(float $speed): string
    {
        $steps = [];

        while ($speed > 2.0) {
            $steps[] = 2.0;
            $speed /= 2.0;
        }

        while ($speed < 0.5) {
            $steps[] = 0.5;
            $speed /= 0.5;
        }

        $steps[] = $speed;

        return implode(',', array_map(static fn (float $step): string => 'atempo=' . self::format($step), $steps));
    }

    public static function format(float $value): string
    {
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }

    private static function clamp(float $speed): float
    {
        return max(
            (float) config('converter.playback_speed.min'),
            min((float) config('converter.playback_speed.max'), $speed),
        );
    }
}

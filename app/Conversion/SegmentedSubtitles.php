<?php

declare(strict_types=1);

namespace App\Conversion;

use App\Models\Conversion;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Moves the cues of an SRT file to where they end up once only some segments of
 * the video are left.
 */
final class SegmentedSubtitles
{
    /** As lenient as FFmpeg's own SRT reader, sites also write "0:0:1,000". */
    private const CUE = '/(\d+:\d{1,2}:\d{1,2}[,.]\d{1,3})[ \t]*-->[ \t]*(\d+:\d{1,2}:\d{1,2}[,.]\d{1,3})[^\n]*\n(.*?)(?=\n[ \t]*\n|\z)/s';

    /**
     * Writes the result next to the source and returns its path. The language
     * stays at the end of the name: "<conversion>.segments.de.srt".
     *
     * @param  array<int, array{start?: float|int, duration?: float|int|null}>  $segments
     */
    public static function write(string $path, array $segments, float $speed = 1.0): string
    {
        $target = preg_replace('/((?:\.[a-z]{2})?\.srt)$/i', '.segments$1', $path);

        $srt = self::toUtf8((string) file_get_contents($path));

        // Otherwise the video would just come out without its subtitles.
        if (trim($srt) !== '' && preg_match(self::CUE, str_replace(["\r\n", "\r"], "\n", $srt)) !== 1) {
            Log::warning('Subtitle file without readable cues', ['file' => basename($path)]);
        }

        file_put_contents($target, self::retime($srt, $segments, $speed));

        return $target;
    }

    public static function sourcePath(Conversion $conversion): string
    {
        $path = $conversion->subtitle_path;

        return str_starts_with($path, '/')
            ? $path
            : Storage::disk($conversion->file->disk)->path($path);
    }

    /**
     * The subtitles for a conversion, moved to fit its segments or its trim.
     * FFmpeg cuts only picture and sound and leaves the cues where they were.
     *
     * @param  float  $speed  Set when the cues are not part of the picture and
     *                        have to follow a speed change themselves.
     */
    public static function pathFor(Conversion $conversion, float $speed = 1.0): string
    {
        $path = self::sourcePath($conversion);

        if (! empty($conversion->segments)) {
            return self::write($path, $conversion->playableSegments(), $speed);
        }

        if (! $conversion->trim_start && ! $conversion->trim_end && $speed === 1.0) {
            return $path;
        }

        $start = (float) $conversion->trim_start;

        return self::write($path, [[
            'start' => $start,
            'duration' => $conversion->trim_end ? $conversion->trim_end - $start : null,
        ]], $speed);
    }

    /**
     * @param  array<int, array{start?: float|int, duration?: float|int|null}>  $segments
     */
    public static function retime(string $srt, array $segments, float $speed = 1.0): string
    {
        preg_match_all(self::CUE, str_replace(["\r\n", "\r"], "\n", $srt), $cues, PREG_SET_ORDER);

        $output = [];
        $offset = 0.0;

        foreach ($segments as $segment) {
            $start = (float) ($segment['start'] ?? 0);
            $end = isset($segment['duration']) ? $start + (float) $segment['duration'] : INF;

            foreach ($cues as [, $cueStart, $cueEnd, $text]) {
                $from = max($start, self::seconds($cueStart));
                $to = min($end, self::seconds($cueEnd));

                if ($to > $from) {
                    $output[] = (count($output) + 1) . "\n"
                        . self::timestamp(($from - $start + $offset) / $speed) . ' --> ' . self::timestamp(($to - $start + $offset) / $speed) . "\n"
                        . $text . "\n";
                }
            }

            $offset += $end - $start;
        }

        return implode("\n", $output);
    }

    /**
     * FFmpeg detects UTF-16 by its byte order mark, so this has to as well.
     */
    private static function toUtf8(string $srt): string
    {
        return match (substr($srt, 0, 2)) {
            "\xFF\xFE" => mb_convert_encoding(substr($srt, 2), 'UTF-8', 'UTF-16LE'),
            "\xFE\xFF" => mb_convert_encoding(substr($srt, 2), 'UTF-8', 'UTF-16BE'),
            default => $srt,
        };
    }

    private static function seconds(string $timestamp): float
    {
        [$hours, $minutes, $seconds] = explode(':', str_replace(',', '.', $timestamp));

        return (int) $hours * 3600 + (int) $minutes * 60 + (float) $seconds;
    }

    private static function timestamp(float $seconds): string
    {
        $milliseconds = (int) round($seconds * 1000);

        return sprintf(
            '%02d:%02d:%02d,%03d',
            intdiv($milliseconds, 3600000),
            intdiv($milliseconds, 60000) % 60,
            intdiv($milliseconds, 1000) % 60,
            $milliseconds % 1000,
        );
    }
}

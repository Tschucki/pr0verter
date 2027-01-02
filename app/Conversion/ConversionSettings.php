<?php

namespace App\Conversion;

use App\Enums\EncodingMode;
use App\Enums\SpeedMode;
use App\Enums\SubtitleMode;
use App\Models\Conversion;
use Illuminate\Support\Str;
use JsonException;

class ConversionSettings
{
    public bool $audio;

    public float $audioQuality;

    public ?float $trimStart;

    public ?float $trimEnd;

    public ?int $maxSize;

    public bool $autoCrop;

    public bool $watermark;

    public bool $interpolation;

    public array $segments;

    public bool $audio_only;

    public bool $rawDownload;

    public SubtitleMode $subtitleMode;

    public EncodingMode $encodingMode;

    public SpeedMode $speedMode;

    public ?float $playbackSpeed;

    public ?int $targetDuration;

    public function __construct(array $settings = [])
    {
        $this->fromArray($settings);
    }

    /**
     * @throws JsonException
     */
    public function __toString(): string
    {
        return json_encode($this->toArray(), JSON_THROW_ON_ERROR);
    }

    public static function fromConversion(Conversion $conversion): ConversionSettings
    {
        return new ConversionSettings($conversion->toArray());
    }

    /**
     * @throws JsonException
     */
    public static function fromString(string $settings): ConversionSettings
    {
        return new ConversionSettings(json_decode($settings, true, 512, JSON_THROW_ON_ERROR));
    }

    public static function fromRequest(array $settings): ConversionSettings
    {
        return new ConversionSettings($settings);
    }

    /**
     * Seconds from "111", "1:51" or "0:01:51"; null when it is not a time.
     */
    public static function parseTime(?string $time): ?int
    {
        if ($time === null || trim($time) === '') {
            return null;
        }

        $time = preg_replace('/\s+/', '', $time);
        $time = preg_replace('/[.,\-]/', ':', $time);

        if (! str_contains($time, ':')) {
            return filter_var($time, FILTER_VALIDATE_INT) !== false ? (int) $time : null;
        }

        $parts = explode(':', $time);

        $parts = array_filter($parts, static fn ($part) => $part !== '');

        foreach ($parts as $part) {
            if (! is_numeric($part)) {
                return null;
            }
        }

        $parts = array_values(array_map('intval', $parts));

        return match (count($parts)) {
            1 => $parts[0],

            2 => (
                $parts[0] >= 0 &&
                $parts[1] >= 0 &&
                $parts[1] < 60
            )
                ? $parts[0] * 60 + $parts[1]
                : null,

            3 => (
                $parts[0] >= 0 &&
                $parts[1] >= 0 &&
                $parts[2] >= 0 &&
                $parts[1] < 60 &&
                $parts[2] < 60
            )
                ? $parts[0] * 3600 + $parts[1] * 60 + $parts[2]
                : null,

            default => null
        };
    }

    /**
     * Like parseTime(), plus a fraction of a second: "1:51,5" is 111.5.
     *
     * The fraction needs a colon before it. Without one, "1.51" and "1,51"
     * keep their meaning of 1:51.
     */
    public static function parsePreciseTime(string|int|float|null $time): ?float
    {
        // Already in seconds, e.g. read back from a stored conversion.
        if (is_int($time) || is_float($time)) {
            return (float) $time;
        }

        $time = preg_replace('/\s+/', '', (string) $time);
        $fraction = 0.0;

        if (preg_match('/^(.*:.*)[.,](\d{1,2})$/', $time, $matches) === 1) {
            $time = $matches[1];
            $fraction = (float) ('0.' . $matches[2]);
        }

        $seconds = self::parseTime($time);

        return $seconds !== null ? $seconds + $fraction : null;
    }

    public function fromArray(array $settings): void
    {
        $settings = $this->convertKeysToSnakeCase($settings);

        $this->audio = $settings['audio'] ?? true;
        $this->audioQuality = $settings['audio_quality'] ?? 1.0;
        $this->trimStart = self::parsePreciseTime($settings['trim_start'] ?? null);
        $this->trimEnd = self::parsePreciseTime($settings['trim_end'] ?? null);
        $this->maxSize = $settings['max_size'] ?? null;
        $this->autoCrop = $settings['auto_crop'] ?? false;
        $this->watermark = $settings['watermark'] ?? false;
        $this->interpolation = $settings['interpolation'] ?? false;
        $this->segments = $settings['segments'] ?? [];
        $this->audio_only = $settings['audio_only'] ?? false;
        $this->rawDownload = $settings['raw_download'] ?? false;
        $this->subtitleMode = isset($settings['subtitle_mode'])
            ? SubtitleMode::from($settings['subtitle_mode'])
            : SubtitleMode::None;
        $this->encodingMode = EncodingMode::tryFrom((string) ($settings['encoding_mode'] ?? '')) ?? EncodingMode::Fast;
        $this->speedMode = SpeedMode::tryFrom((string) ($settings['speed_mode'] ?? '')) ?? SpeedMode::None;
        $this->playbackSpeed = $this->speedMode === SpeedMode::Manual && isset($settings['playback_speed'])
            ? (float) $settings['playback_speed']
            : null;

        $this->targetDuration = $this->speedMode === SpeedMode::Fit
            ? self::parseTime(isset($settings['target_duration']) ? (string) $settings['target_duration'] : null)
            : null;

        if ($this->speedMode === SpeedMode::Manual && $this->playbackSpeed === null) {
            $this->speedMode = SpeedMode::None;
        }

        if ($this->rawDownload === true) {
            $this->audio = true;
            $this->audioQuality = 1.0;
            $this->maxSize = null;
            $this->autoCrop = false;
            $this->watermark = false;
            $this->interpolation = false;
            $this->trimStart = null;
            $this->trimEnd = null;
            $this->segments = [];
            $this->audio_only = false;
            $this->subtitleMode = SubtitleMode::None;
            $this->encodingMode = EncodingMode::Fast;
            $this->speedMode = SpeedMode::None;
            $this->playbackSpeed = null;
            $this->targetDuration = null;

            return;
        }

        if ($this->audio_only === true) {
            $this->audio = true;
            $this->autoCrop = false;
            $this->watermark = false;
            $this->interpolation = false;
            $this->segments = [];
            $this->subtitleMode = SubtitleMode::None;
            $this->encodingMode = EncodingMode::Fast;
            $this->speedMode = SpeedMode::None;
            $this->playbackSpeed = null;
            $this->targetDuration = null;
        }

        if (count($this->segments) > 0) {
            $this->trimEnd = null;
            $this->trimStart = null;
        }
    }

    public function toArray(): array
    {
        return [
            'audio' => $this->audio,
            'audio_quality' => $this->audioQuality,
            'trim_start' => $this->trimStart,
            'trim_end' => $this->trimEnd,
            'max_size' => $this->maxSize,
            'auto_crop' => $this->autoCrop,
            'watermark' => $this->watermark,
            'interpolation' => $this->interpolation,
            'segments' => $this->segments,
            'subtitle_mode' => $this->subtitleMode->value,
            'audio_only' => $this->audio_only,
            'raw_download' => $this->rawDownload,
            'encoding_mode' => $this->encodingMode->value,
            'speed_mode' => $this->speedMode->value,
            'playback_speed' => $this->playbackSpeed,
            'target_duration' => $this->targetDuration,
        ];
    }

    private function convertKeysToSnakeCase(array $array): array
    {
        $result = [];

        foreach ($array as $key => $value) {
            $result[Str::snake($key)] = $value;
        }

        return $result;
    }
}

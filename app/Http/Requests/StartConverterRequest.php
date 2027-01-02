<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Conversion\ConversionSettings;
use App\Rules\PublicUrl;
use App\Rules\VideoRule;
use Closure;
use Illuminate\Foundation\Http\FormRequest;

class StartConverterRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'file' => [
                'nullable',
                'bail',
                'required_without:url',
                'file',
                'max:' . ((int) config('converter.upload.max_size_mb') * 1024),
                new VideoRule,
            ],
            'url' => [
                'nullable',
                'bail',
                'required_without:file',
                'string',
                'max:2048',
                'url:http,https',
                new PublicUrl,
            ],
            'audio' => 'required|boolean',
            'audioQuality' => 'required|numeric|min:0.01|max:1',
            'trimStart' => ['bail', 'nullable', 'string', 'max:20', self::validTime(...)],
            'trimEnd' => [
                'bail',
                'nullable',
                'string',
                'max:20',
                self::validTime(...),
                function (string $attribute, mixed $value, Closure $fail): void {
                    $start = ConversionSettings::parsePreciseTime((string) $this->input('trimStart')) ?? 0.0;

                    if (ConversionSettings::parsePreciseTime($value) <= $start) {
                        $fail('Der Endzeitpunkt muss nach dem Startzeitpunkt liegen.');
                    }
                },
            ],
            'maxSize' => 'nullable|numeric|min:10|max:2000',
            'encodingMode' => 'nullable|string|in:fast,best',
            'speedMode' => 'nullable|string|in:none,fit,manual',
            'targetDuration' => [
                'bail',
                'nullable',
                'string',
                'max:20',
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $seconds = ConversionSettings::parseTime($value);
                    $max = (int) config('converter.playback_speed.max_duration');

                    if ($seconds === null || $seconds < 1 || $seconds > $max) {
                        $fail('Die Zieldauer muss zwischen 1 Sekunde und ' . gmdate($max >= 3600 ? 'G:i:s' : 'i:s', $max) . ' liegen.');
                    }
                },
            ],
            'playbackSpeed' => 'nullable|required_if:speedMode,manual|numeric|min:' . config('converter.playback_speed.min') . '|max:' . config('converter.playback_speed.max'),
            // Each segment adds trim filters to one FFmpeg filter graph.
            'segments' => 'nullable|array|max:20',
            'segments.*' => 'array:start,duration',
            'segments.*.start' => 'required|numeric|min:0|max:86400',
            'segments.*.duration' => 'nullable|numeric|min:0.1|max:86400',
            'autoCrop' => 'nullable|boolean',
            'watermark' => 'nullable|boolean',
            'subtitleMode' => 'nullable|string|in:none,soft,burn',
            'audio_only' => 'nullable|boolean',
            'rawDownload' => 'nullable|boolean',
        ];
    }

    private static function validTime(string $attribute, mixed $value, Closure $fail): void
    {
        if (ConversionSettings::parsePreciseTime($value) === null) {
            $fail('Angabe in Sekunden oder als M:SS, z. B. 1:51.');
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Conversion\ConversionSettings;
use App\Rules\VideoRule;
use App\Services\UrlGuard;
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
                static function (string $attribute, mixed $value, Closure $fail): void {
                    $reason = app(UrlGuard::class)->check((string) $value);

                    if ($reason !== null) {
                        $fail($reason);
                    }
                },
            ],
            'audio' => 'required|boolean',
            'audioQuality' => 'required|numeric|min:0.01|max:1',
            'trimStart' => 'nullable|string|max:20',
            'trimEnd' => 'nullable|string|max:20',
            'maxSize' => 'nullable|numeric|min:10|max:2000',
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
            'segments.*.duration' => 'nullable|numeric|min:1|max:86400',
            'autoCrop' => 'nullable|boolean',
            'watermark' => 'nullable|boolean',
            'subtitleMode' => 'nullable|string|in:none,soft,burn',
            'audio_only' => 'nullable|boolean',
            'rawDownload' => 'nullable|boolean',
        ];
    }
}

<?php

namespace App\Models;

use App\Contracts\MediaFilterOperation;
use App\Contracts\MediaFormatOperation;
use App\Conversion\MediaOperations\AddPr0GrammWatermarkFilterOperation;
use App\Conversion\MediaOperations\AudioExtractionOperation;
use App\Conversion\MediaOperations\AudioQualityFilterOperation;
use App\Conversion\MediaOperations\AudioSampleRateLimitFilterOperation;
use App\Conversion\MediaOperations\AutoCropFilterOperation;
use App\Conversion\MediaOperations\BurnSubtitlesFilterOperation;
use App\Conversion\MediaOperations\EmbedSubtitlesFormatOperation;
use App\Conversion\MediaOperations\FramerateLimitFilterOperation;
use App\Conversion\MediaOperations\InterpolateFilterOperation;
use App\Conversion\MediaOperations\MaxSizeOperation;
use App\Conversion\MediaOperations\MultiSegmentTrimOperation;
use App\Conversion\MediaOperations\PlaybackSpeedFilterOperation;
use App\Conversion\MediaOperations\RemoveAudioFilterOperation;
use App\Conversion\MediaOperations\RotationFilterOperation;
use App\Conversion\MediaOperations\ShortEdgeScalingFilterOperation;
use App\Conversion\MediaOperations\TrimFilterOperation;
use App\Enums\ConversionStatus;
use App\Enums\SpeedMode;
use App\Enums\SubtitleMode;
use App\Enums\SubtitleStatus;
use App\Observers\ConversionObserver;
use App\Support\LiveProgress;
use App\ValueObjects\ConversionFailure;
use Database\Factories\ConversionFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

#[ObservedBy(ConversionObserver::class)]
class Conversion extends Model
{
    /** @use HasFactory<ConversionFactory> */
    use HasFactory;

    use HasUuids;

    public const ERROR_MESSAGE_MAX_LENGTH = 255;

    protected $guarded = [];

    /**
     * Technical output (paths, commands) and the session ID stay on the
     * server: toArray() goes to the browser and the broadcast channel.
     */
    protected $hidden = [
        'error_details',
        'session_id',
    ];

    protected $casts = [
        'audio' => 'boolean',
        'interpolation' => 'boolean',
        'auto_crop' => 'boolean',
        'max_size' => 'integer',
        'audio_quality' => 'float',
        'watermark' => 'boolean',
        'downloadable' => 'boolean',
        'segments' => 'array',
        'audio_only' => 'boolean',
        'raw_download' => 'boolean',
        'speed_mode' => SpeedMode::class,
        'playback_speed' => 'float',
        'target_duration' => 'integer',
        'subtitle_mode' => SubtitleMode::class,
        'subtitle_status' => SubtitleStatus::class,
        'metadata' => 'array',
        'status' => ConversionStatus::class,
    ];

    public function toArray(): array
    {
        $array = parent::toArray();
        $array['progress'] = $this->getProgress();
        $array['public'] = $this->getPublicAttribute();
        $array['redirects_to_source'] = $this->url !== null && $this->sourceRedirect()->exists();
        // The last progress of the running step, so a reload does not show an
        // empty step until the next event.
        $array['live_progress'] = [
            'download' => $this->status === ConversionStatus::DOWNLOADING ? LiveProgress::get($this->id, LiveProgress::DOWNLOAD) : null,
            'encoding' => $this->status === ConversionStatus::PROCESSING ? LiveProgress::get($this->id, LiveProgress::ENCODING) : null,
        ];

        return $array;
    }

    /**
     * Marks the conversion as failed and logs the failure in one shape, so
     * every failed conversion can be traced from the log or the statistics.
     */
    public function markFailed(ConversionFailure $failure, string $stage, ?Throwable $exception = null): void
    {
        $details = $failure->details !== null
            ? Str::limit($failure->details, ConversionFailure::DETAILS_MAX_LENGTH)
            : null;

        $this->update([
            'status' => ConversionStatus::FAILED,
            'error_message' => $failure->message,
            'error_details' => $details,
        ]);

        Log::log($failure->expected ? 'warning' : 'error', 'Conversion failed', array_filter([
            'conversion_id' => $this->id,
            'stage' => $stage,
            'source' => $this->url !== null ? (parse_url($this->url, PHP_URL_HOST) ?: $this->url) : 'upload',
            'message' => $failure->message,
            'details' => $details,
            'exception' => $exception,
        ], static fn (mixed $value): bool => $value !== null));
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(File::class);
    }

    public function sourceRedirect(): HasOne
    {
        return $this->hasOne(SourceRedirect::class);
    }

    public function getProgress(): array
    {
        return [
            [
                'order' => 1,
                'completed' => $this->status !== ConversionStatus::PENDING,
                'current_step' => $this->status === ConversionStatus::PENDING,
                'status' => ConversionStatus::PENDING,
                'title' => 'Warte auf Worker',
                'description' => 'Es wird auf einen freien Worker gewartet.',
                'visible' => true,
            ],
            [
                'order' => 2,
                'completed' => $this->status === ConversionStatus::PROCESSING || $this->status === ConversionStatus::PREPARING || $this->status === ConversionStatus::FINISHED || $this->status === ConversionStatus::FAILED || $this->status === ConversionStatus::CANCELED,
                'current_step' => $this->status === ConversionStatus::DOWNLOADING,
                'status' => ConversionStatus::DOWNLOADING,
                'title' => 'Download läuft',
                'description' => 'Es wird versucht das Video herunterzuladen.',
                'visible' => $this->url !== null,
            ],
            [
                'order' => 3,
                'completed' => $this->status === ConversionStatus::PROCESSING || $this->status === ConversionStatus::FINISHED || $this->status === ConversionStatus::FAILED || $this->status === ConversionStatus::CANCELED,
                'current_step' => $this->status === ConversionStatus::PREPARING,
                'status' => ConversionStatus::PREPARING,
                'title' => 'Vorbereitungen',
                'description' => 'Die Konvertierung wird vorbereitet. Berechnung von Bitrates und anderen Einstellungen.',
                'visible' => true,
            ],
            [
                'order' => 4,
                'completed' => $this->status === ConversionStatus::FINISHED || $this->status === ConversionStatus::FAILED || $this->status === ConversionStatus::CANCELED,
                'current_step' => $this->status === ConversionStatus::PROCESSING,
                'status' => ConversionStatus::PROCESSING,
                'title' => 'Konvertierung läuft',
                'description' => 'Das Video wird verarbeitet.',
                'visible' => true,
            ],
            [
                'order' => 5,
                'completed' => $this->status === ConversionStatus::FINISHED,
                'current_step' => $this->status === ConversionStatus::FINISHED,
                'status' => ConversionStatus::FINISHED,
                'title' => 'Konvertierung abgeschlossen',
                'description' => 'Das Video wurde erfolgreich konvertiert und kann heruntergeladen werden.',
                'visible' => $this->status !== ConversionStatus::CANCELED && $this->status !== ConversionStatus::FAILED,
            ],
            [
                'order' => 6,
                'completed' => $this->status === ConversionStatus::FAILED,
                'current_step' => $this->status === ConversionStatus::FAILED,
                'status' => ConversionStatus::FAILED,
                'title' => 'Konvertierung fehlgeschlagen',
                // The list shows error_message below the description.
                'description' => 'Die Konvertierung ist fehlgeschlagen.',
                'visible' => $this->status === ConversionStatus::FAILED,
            ],
            [
                'order' => 7,
                'completed' => $this->status === ConversionStatus::CANCELED,
                'current_step' => $this->status === ConversionStatus::CANCELED,
                'status' => ConversionStatus::CANCELED,
                'title' => 'Konvertierung abgebrochen',
                'description' => 'Die Konvertierung wurde abgebrochen.',
                'visible' => $this->status === ConversionStatus::CANCELED,
            ],
        ];
    }

    /**
     * @return MediaFilterOperation[]
     * */
    public function getMediaOperations(): array
    {
        if ($this->raw_download) {
            return [];
        }

        // Audio-only exports as Mp3, and every operation below registers a
        // filter through FFMpeg's video filter channel, which rejects a
        // non-video format when the command is built.
        if ($this->audio_only) {
            return [];
        }

        $operations = [];

        if (isset($this->metadata['rotation']) && $this->metadata['rotation'] !== 0) {
            $operations[] = new RotationFilterOperation($this);
        }

        $operations[] = new FramerateLimitFilterOperation($this);

        $operations[] = new AudioSampleRateLimitFilterOperation($this);

        if ($this->auto_crop) {
            $operations[] = new AutoCropFilterOperation($this);
        }

        if ($this->quality_tier) {
            $operations[] = new ShortEdgeScalingFilterOperation($this);
        }

        if ($this->audio === false) {
            $operations[] = new RemoveAudioFilterOperation;
        }

        if ($this->trim_start || $this->trim_end) {
            $operations[] = new TrimFilterOperation($this);
        }

        if ($this->subtitle_mode === SubtitleMode::Burn && $this->subtitle_path !== null) {
            $operations[] = new BurnSubtitlesFilterOperation($this);
        }

        if ($this->watermark) {
            $operations[] = new AddPr0GrammWatermarkFilterOperation($this);
        }

        $segments = $this->segments ?? [];

        if (! empty($segments)) {
            $operations[] = new MultiSegmentTrimOperation($this, $segments);
        }

        // After burned-in subtitles, which are timed by the source timestamps.
        $operations[] = new PlaybackSpeedFilterOperation($this);

        if ($this->interpolation) {
            $operations[] = new InterpolateFilterOperation($this);
        }

        foreach (config('converter.default_operations') as $operation) {
            $operations[] = new $operation($this);
        }

        return $operations;
    }

    /**
     * @return MediaFormatOperation[]
     * */
    public function getFormatOperations(): array
    {
        if ($this->raw_download) {
            return [];
        }

        $operations = [];

        foreach (config('converter.default_format_operations') as $operation) {
            $operations[] = new $operation($this);
        }

        if ($this->audio_only) {
            $operations[] = new AudioExtractionOperation($this);

            return $operations;
        }

        if ($this->max_size) {
            $operations[] = new MaxSizeOperation($this);
        }

        if ($this->audio_quality) {
            $operations[] = new AudioQualityFilterOperation($this);
        }

        if ($this->subtitle_mode === SubtitleMode::Soft && $this->subtitle_path !== null) {
            $operations[] = new EmbedSubtitlesFormatOperation($this);
        }

        return $operations;
    }

    public function statistic(): BelongsTo
    {
        return $this->belongsTo(Statistic::class);
    }

    public function trackStatistic(): void
    {
        $conversionEnd = $this->status === ConversionStatus::FINISHED ? now() : null;

        $updateValues = [
            'mime_type' => $this->file->mime_type ?? '',
            'extension' => $this->file->extension ?? '',
            'size' => $this->file->size ?? 0,
            'status' => $this->status,
            'audio' => $this->audio,
            'audio_only' => $this->audio_only,
            'raw_download' => $this->raw_download,
            'auto_crop' => $this->auto_crop,
            'watermark' => $this->watermark,
            'interpolation' => $this->interpolation,
            'audio_quality' => $this->audio_quality,
            'trim_start' => $this->trim_start,
            'trim_end' => $this->trim_end,
            'segments' => $this->segments,
            'max_size' => $this->max_size,
            'speed_mode' => $this->speed_mode ?? SpeedMode::None,
            'playback_speed' => $this->playback_speed,
            'target_duration' => $this->target_duration,
            'url' => $this->url,
            'subtitle_mode' => $this->subtitle_mode,
            'subtitle_status' => $this->subtitle_status,
            'conversion_started_at' => $this->created_at,
            'conversion_ended_at' => $conversionEnd,
            'error_message' => $this->error_message,
            'error_details' => $this->error_details,
        ];

        $stat = Statistic::where('conversion_id', $this->id)->first();

        if ($stat) {
            if ($stat->mime_type !== '' && $stat->mime_type !== $updateValues['mime_type']) {
                $updateValues['mime_type'] = $stat->mime_type;
            }
            if ($stat->extension !== '' && $stat->extension !== $updateValues['extension']) {
                $updateValues['extension'] = $stat->extension;
            }
            if ($stat->size !== 0 && $stat->size !== $updateValues['size']) {
                $updateValues['size'] = $stat->size;
            }
            if ($stat->size === 0) {
                $updateValues['size'] = $this->file->size ?? 0;
            }

            $stat->update($updateValues);
        } else {
            Statistic::create(array_merge($updateValues, ['conversion_id' => $this->id]));
        }
    }

    public function getPublicAttribute(): bool
    {
        return (bool) $this->file?->isPublic();
    }

    /**
     * Error texts from yt-dlp, FFmpeg or exceptions can be far longer than the
     * column. The cut includes the ellipsis, so the value always fits.
     *
     * @return Attribute<?string, ?string>
     */
    protected function errorMessage(): Attribute
    {
        return Attribute::make(
            get: static fn (?string $value): ?string => $value,
            set: static fn (?string $value): ?string => $value === null
                ? null
                : mb_strimwidth($value, 0, self::ERROR_MESSAGE_MAX_LENGTH, '…', 'UTF-8'),
        );
    }
}

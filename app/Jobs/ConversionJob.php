<?php

namespace App\Jobs;

use App\Conversion\Formats\H264Format;
use App\Conversion\PlaybackSpeed;
use App\Enums\ConversionStatus;
use App\Events\ConversionProgressEvent;
use App\Models\Conversion;
use App\Services\MediaGuard;
use App\Services\ThumbnailService;
use App\Services\VideoAnalysisService;
use App\Support\LiveProgress;
use App\ValueObjects\ConversionFailure;
use App\ValueObjects\VideoMetadata;
use FFMpeg\Exception\RuntimeException as FFMpegRuntimeException;
use FFMpeg\FFProbe;
use FFMpeg\Format\Audio\DefaultAudio;
use FFMpeg\Format\Audio\Mp3;
use FFMpeg\Format\Video\DefaultVideo;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use RuntimeException;
use Throwable;

class ConversionJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * FFmpeg reports progress many times a second; the UI needs about one
     * update a second, and the cancel check costs a query.
     */
    private const PROGRESS_INTERVAL_SECONDS = 1.0;

    private string $conversionId;

    public function __construct(string $conversionId)
    {
        $this->conversionId = $conversionId;
    }

    /**
     * Seconds left from the speed of the last few seconds. FFmpeg's own value
     * only covers the current pass, and the average since the start is too
     * low once the slower second pass begins.
     *
     * @param  array<int, array{0: float, 1: int}>  $samples  Time and percentage, oldest first; trimmed to the window.
     */
    public static function estimateRemainingSeconds(array &$samples, float $now, float $windowSeconds = 15.0): ?int
    {
        $samples = array_values(array_filter(
            $samples,
            static fn (array $sample): bool => $now - $sample[0] <= $windowSeconds,
        ));

        if (count($samples) < 2) {
            return null;
        }

        [$firstAt, $firstPercentage] = $samples[0];
        [$lastAt, $lastPercentage] = $samples[count($samples) - 1];

        $span = $lastAt - $firstAt;
        $gained = $lastPercentage - $firstPercentage;

        if ($span < 2.0 || $gained <= 0 || $lastPercentage >= 100) {
            return null;
        }

        return (int) round((100 - $lastPercentage) * $span / $gained);
    }

    public function uniqueId(): string
    {
        return $this->conversionId;
    }

    public function handle(): void
    {
        $conversion = Conversion::find($this->conversionId);

        // Checked before the status update, which would otherwise overwrite a
        // cancel that arrived while the job was still waiting in the queue.
        if ($conversion === null || ! $this->shouldContinue()) {
            return;
        }

        $conversion->update([
            'status' => 'preparing',
        ]);

        $conversion = $conversion->loadMissing('file');

        // Covers uploads (stored under a new name and extension since the
        // upload check) and downloads, which no upload check has seen. A raw
        // download is checked too: it goes back to the user unchanged.
        $sourcePath = Storage::disk($conversion->file->disk)->path($conversion->file->filename);

        if (! app(MediaGuard::class)->isAllowedMedia($sourcePath)) {
            $conversion->markFailed(new ConversionFailure(
                'Die Datei ist kein unterstütztes Video- oder Audioformat.',
                'Source rejected by MediaGuard: ' . $conversion->file->filename,
                expected: true,
            ), 'analysis');

            return;
        }

        if ($conversion->raw_download) {
            $this->finishWithoutEncoding($conversion);

            return;
        }

        $filePath = Storage::disk($conversion->file->disk)->path($conversion->file->filename);

        try {
            $metadata = app(VideoAnalysisService::class)->analyze($filePath);
        } catch (FFMpegRuntimeException $e) {
            // Broken or truncated upload: FFprobe cannot read its header.
            $conversion->markFailed(
                ConversionFailure::fromException($e, 'Die Datei ist beschädigt oder kein gültiges Video.', expected: true),
                'analysis',
            );

            return;
        }

        $qualityTier = $metadata->getQualityTier();

        $conversion->update([
            'metadata' => [
                'width' => $metadata->width,
                'height' => $metadata->height,
                'duration' => $metadata->duration,
                'framerate' => $metadata->framerate,
                'rotation' => $metadata->rotation,
                'audio_sample_rate' => $metadata->audioSampleRate,
                'video_codec' => $metadata->videoCodec?->value,
                'audio_codec' => $metadata->audioCodec?->value,
            ],
            'quality_tier' => $qualityTier->value,
        ]);

        $conversion->refresh();
        if ($conversion->thumbnail_path === null
            && $metadata->videoCodec !== null
            && $conversion->audio_only === false
        ) {
            app(ThumbnailService::class)
                ->captureSourceFrame($conversion, $metadata->duration);
        }

        $conversionNeeded = $this->checkIfConversionIsActuallyNeeded($conversion, $metadata);

        if ($conversionNeeded === false) {
            $conversion->update([
                'status' => 'finished',
                'downloadable' => true,
            ]);

            return;
        }

        if ($conversion->audio_only) {
            $format = new Mp3;
            $newFileName = pathinfo($conversion->file->filename, PATHINFO_FILENAME) . '.mp3';
        } else {
            $format = new H264Format($qualityTier);
            $baseFileName = pathinfo($conversion->file->filename, PATHINFO_FILENAME);

            if (pathinfo($conversion->file->filename, PATHINFO_EXTENSION) === 'mp4') {
                $newFileName = $baseFileName . '_converted.mp4';
            } else {
                $newFileName = $baseFileName . '.mp4';
            }
        }

        $this->performEncoding($conversion, $format, $newFileName);
    }

    /**
     * Runs when the worker gives up on the job (uncaught exception, timeout,
     * killed worker picked up again) so the conversion does not hang in
     * "preparing" or "processing".
     */
    public function failed(?Throwable $exception): void
    {
        // The worker reports the exception itself, so it is only recorded here.
        Conversion::whereKey($this->conversionId)
            ->whereNotIn('status', [ConversionStatus::FINISHED, ConversionStatus::FAILED, ConversionStatus::CANCELED])
            ->first()
            ?->markFailed(new ConversionFailure(
                $exception instanceof MaxAttemptsExceededException
                    ? 'Die Konvertierung hat zu lange gedauert oder wurde unterbrochen.'
                    : ConversionFailure::GENERIC_ENCODING_MESSAGE,
                $exception !== null ? ConversionFailure::describe($exception) : null,
            ), 'worker');
    }

    /**
     * Raw downloads keep the source file untouched: no media operations, no
     * size limit, no re-encoding. Metadata and thumbnail are best-effort only
     * so the list view still has something to show.
     */
    private function finishWithoutEncoding(Conversion $conversion): void
    {
        try {
            $filePath = Storage::disk($conversion->file->disk)->path($conversion->file->filename);
            $metadata = app(VideoAnalysisService::class)->analyze($filePath);

            $conversion->update([
                'metadata' => [
                    'width' => $metadata->width,
                    'height' => $metadata->height,
                    'duration' => $metadata->duration,
                    'framerate' => $metadata->framerate,
                    'rotation' => $metadata->rotation,
                    'audio_sample_rate' => $metadata->audioSampleRate,
                    'video_codec' => $metadata->videoCodec?->value,
                    'audio_codec' => $metadata->audioCodec?->value,
                ],
                'quality_tier' => $metadata->getQualityTier()->value,
            ]);

            $conversion->refresh();

            if ($conversion->thumbnail_path === null && $metadata->videoCodec !== null) {
                app(ThumbnailService::class)->captureSourceFrame($conversion, $metadata->duration);
            }
        } catch (Throwable $e) {
            Log::warning('Raw download analysis failed', [
                'conversionId' => $conversion->id,
                'exception' => $e->getMessage(),
            ]);
        }

        $conversion->update([
            'status' => ConversionStatus::FINISHED,
            'downloadable' => true,
        ]);
    }

    private function checkIfConversionIsActuallyNeeded(Conversion $conversion, VideoMetadata $metadata): bool
    {
        $file = $conversion->file;
        $storage = Storage::disk($file->disk);
        $extension = pathinfo($storage->path($file->filename), PATHINFO_EXTENSION);

        if ($conversion->audio_only) {
            return $extension !== 'mp3';
        }

        $hasCompatibleCodec = $metadata->videoCodec && $metadata->videoCodec->isSupported();
        $hasCompatibleFormat = in_array($extension, ['mp4', 'webm', 'mov'], true);

        $isWithinSizeLimit = true;
        if ($conversion->max_size) {
            $isWithinSizeLimit = $storage->size($file->filename) <= $conversion->max_size * 1024 * 1024;
        }

        $hasCustomOperations =
            $conversion->audio_quality !== 1 ||
            $conversion->audio === false ||
            $conversion->watermark === true ||
            $conversion->auto_crop === true ||
            $conversion->trim_start !== null ||
            $conversion->trim_end !== null ||
            ! empty($conversion->segments) ||
            PlaybackSpeed::resolve($conversion, $metadata->duration) !== 1.0;

        if ($hasCustomOperations) {
            return true;
        }

        return ! ($hasCompatibleCodec && $hasCompatibleFormat && $isWithinSizeLimit);
    }

    private function shouldContinue(): bool
    {
        $conversion = Conversion::find($this->conversionId);

        return $conversion && $conversion->status !== ConversionStatus::CANCELED;
    }

    private function performEncoding(
        Conversion $conversion,
        DefaultAudio $format,
        string $newFileName,
    ): void {
        // Building the operations probes the file again, so it fails like the
        // encoding does instead of escaping to the worker and being retried.
        try {
            $mediaOperations = $conversion->getMediaOperations();

            $media = FFMpeg::fromDisk($conversion->file->disk)
                ->open($conversion->file->filename);

            foreach ($mediaOperations as $operation) {
                $media = $operation->applyToMedia($media);
            }

            $conversion->update([
                'status' => 'processing',
            ]);

            $originalFileSize = Storage::disk($conversion->file->disk)->size($conversion->file->filename);

            Log::info('Starting encoding with Two-Pass', [
                'maxSize' => $conversion->max_size,
                'conversionId' => $conversion->id,
            ]);

            $formatOperations = $conversion->getFormatOperations();
            foreach ($formatOperations as $operation) {
                $format = $operation->applyToFormat($format);
            }

            $recentProgress = [];
            $lastCheckAt = null;
            $lastPercentage = null;
            // Placed before the source's "-i": FFmpeg reads only local files
            // with the allowed demuxers, also for anything nested in the source.
            if ($format instanceof DefaultVideo) {
                $format->setInitialParameters([
                    ...($format->getInitialParameters() ?? []),
                    ...app(MediaGuard::class)->inputOptions(),
                ]);
            }

            $media->export()
                ->inFormat($format)
                ->onProgress(function ($percentage, $remaining, $rate) use ($conversion, &$recentProgress, &$lastCheckAt, &$lastPercentage) {
                    $percentage = (int) $percentage;
                    $now = microtime(true);

                    if ($percentage < 100 && $lastCheckAt !== null && $now - $lastCheckAt < self::PROGRESS_INTERVAL_SECONDS) {
                        return;
                    }

                    $lastCheckAt = $now;

                    if (! $this->shouldContinue()) {
                        throw new RuntimeException('Konvertierung wurde abgebrochen');
                    }

                    if ($percentage === $lastPercentage) {
                        return;
                    }

                    $lastPercentage = $percentage;

                    $recentProgress[] = [$now, $percentage];
                    $estimate = self::estimateRemainingSeconds($recentProgress, $now);

                    $event = new ConversionProgressEvent($conversion->id, $percentage, $estimate, $rate);
                    LiveProgress::remember($conversion->id, LiveProgress::ENCODING, $event->broadcastWith());
                    $event->send();
                })
                ->toDisk($conversion->file->disk)
                ->save($newFileName)
                ->cleanupTemporaryFiles();

            $outputFileSize = Storage::disk($conversion->file->disk)->size($newFileName);

            Log::info('Encoding completed', [
                'originalSize' => $originalFileSize,
                'outputSize' => $outputFileSize,
                'maxSize' => $conversion->max_size * 1024 * 1024,
            ]);

            $oldFileName = $conversion->file->filename;

            $conversion->file->update([
                'filename' => $newFileName,
                'extension' => pathinfo($newFileName, PATHINFO_EXTENSION),
                'size' => $outputFileSize,
                'mime_type' => Storage::disk($conversion->file->disk)->mimeType($newFileName),
            ]);

            if ($oldFileName !== $newFileName && Storage::disk($conversion->file->disk)->exists($oldFileName)) {
                Storage::disk($conversion->file->disk)->delete($oldFileName);
                Log::info('Deleted old input file', ['filename' => $oldFileName]);
            }

            if ($conversion->audio_only === false) {
                try {
                    $outputAbsolutePath = Storage::disk($conversion->file->disk)->path($newFileName);
                    $outputDuration = (float) FFProbe::create()
                        ->format($outputAbsolutePath)
                        ->get('duration');

                    app(ThumbnailService::class)->captureOutputFrame(
                        $conversion->fresh(),
                        $conversion->file->disk,
                        $newFileName,
                        $outputDuration,
                    );
                } catch (Throwable $e) {
                    Log::warning('Output thumbnail probe/capture failed', [
                        'conversion' => $conversion->id,
                        'exception' => $e->getMessage(),
                    ]);
                }
            }

            $conversion->update([
                'status' => 'finished',
                'downloadable' => true,
            ]);

        } catch (Throwable $e) {
            if (! $this->shouldContinue()) {
                Log::info('Conversion canceled while encoding', ['conversion_id' => $conversion->id]);

                $conversion->update([
                    'status' => ConversionStatus::CANCELED,
                    'error_message' => null,
                ]);

                return;
            }

            $failure = ConversionFailure::fromEncodingException($e);
            $conversion->markFailed($failure, 'encoding', $e);

            // Caught here, so the worker does not report it: without this the
            // cause never reaches Nightwatch. A broken source is no app error.
            if (! $failure->expected) {
                report($e);
            }
        }
    }
}

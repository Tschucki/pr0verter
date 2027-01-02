<?php

namespace App\Jobs;

use App\Conversion\Formats\H264Format;
use App\Conversion\MediaOperations\MultiSegmentTrimOperation;
use App\Conversion\MediaOperations\TrimFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Conversion\StreamCopy;
use App\Enums\ConversionStatus;
use App\Enums\EncodingMode;
use App\Enums\QualityTier;
use App\Enums\SpeedMode;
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
                'has_audio' => $metadata->hasAudio,
                'seekable' => $metadata->isSeekable,
                'video_codec' => $metadata->videoCodec?->value,
                'audio_codec' => $metadata->audioCodec?->value,
            ],
            'quality_tier' => $qualityTier->value,
        ]);

        // A song, maybe with a cover image: there is no picture to convert.
        if ($metadata->width === 0 && $metadata->hasAudio && ! $conversion->audio_only) {
            if (! empty($conversion->segments) || ($conversion->speed_mode ?? SpeedMode::None) !== SpeedMode::None) {
                $conversion->markFailed(new ConversionFailure(
                    'Die Datei enthält nur Ton. Segmente und Tempo gehen nur mit Videos, Start und Ende auch hier.',
                    'Segments or speed change requested for a source without a picture',
                    expected: true,
                ), 'analysis');

                return;
            }

            $conversion->update(['audio_only' => true]);
        }

        if ($conversion->audio_only && $metadata->width > 0 && ! $metadata->hasAudio) {
            $conversion->markFailed(new ConversionFailure(
                'Das Video hat keinen Ton.',
                'Audio-only export of a source without sound',
                expected: true,
            ), 'analysis');

            return;
        }

        $conversion->refresh();
        if ($conversion->thumbnail_path === null
            && $metadata->width > 0
            && $conversion->audio_only === false
        ) {
            app(ThumbnailService::class)
                ->captureSourceFrame($conversion, $metadata->duration);
        }

        if (! $this->hasUsableTrim($conversion, $metadata)) {
            $conversion->markFailed(new ConversionFailure(
                'Der gewählte Ausschnitt liegt außerhalb des Videos.',
                "Trim {$conversion->trim_start} - {$conversion->trim_end} of {$metadata->duration} seconds",
                expected: true,
            ), 'analysis');

            return;
        }

        if ($conversion->audio_only) {
            $isMp3 = pathinfo($conversion->file->filename, PATHINFO_EXTENSION) === 'mp3';

            if ($isMp3 && ! ($conversion->trim_start || $conversion->trim_end)) {
                $conversion->update([
                    'status' => 'finished',
                    'downloadable' => true,
                ]);

                return;
            }

            $newFileName = $this->outputFileName($conversion, 'mp3');

            if ($isMp3 && $this->finishWithStreamCopy($conversion, $metadata, $newFileName)) {
                return;
            }

            $this->performEncoding($conversion, $this->format($conversion), $newFileName);

            return;
        }

        $newFileName = $this->outputFileName($conversion, 'mp4');
        $sourceSize = Storage::disk($conversion->file->disk)->size($conversion->file->filename);

        if (StreamCopy::isSufficient($conversion, $metadata, $sourceSize)
            && $this->finishWithStreamCopy($conversion, $metadata, $newFileName)
        ) {
            return;
        }

        $this->performEncoding($conversion, $this->format($conversion), $newFileName);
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

            if ($conversion->thumbnail_path === null && $metadata->width > 0) {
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

    /**
     * FFmpeg cannot read and write the same file, so a source that already has
     * the output's extension gets a suffix.
     */
    private function outputFileName(Conversion $conversion, string $extension): string
    {
        $source = $conversion->file->filename;
        $suffix = strtolower(pathinfo($source, PATHINFO_EXTENSION)) === $extension ? '_converted' : '';

        return pathinfo($source, PATHINFO_FILENAME) . $suffix . '.' . $extension;
    }

    private function hasUsableTrim(Conversion $conversion, VideoMetadata $metadata): bool
    {
        $selectsPart = $conversion->trim_start || $conversion->trim_end || ! empty($conversion->segments);

        if (! $selectsPart || $metadata->duration <= 0) {
            return true;
        }

        return PlaybackSpeed::selectedDuration($conversion, $metadata->duration) > 0;
    }

    /**
     * @return bool False when copying failed and the source has to be encoded.
     */
    private function finishWithStreamCopy(Conversion $conversion, VideoMetadata $metadata, string $newFileName): bool
    {
        $disk = Storage::disk($conversion->file->disk);
        $source = $disk->path($conversion->file->filename);
        $target = $disk->path($newFileName);

        $conversion->update([
            'status' => ConversionStatus::PROCESSING,
        ]);

        try {
            if ($conversion->audio_only) {
                app(StreamCopy::class)->cutMp3(
                    $source,
                    $target,
                    (float) ($conversion->trim_start ?? 0),
                    PlaybackSpeed::selectedDuration($conversion, $metadata->duration),
                );
            } else {
                app(StreamCopy::class)->copyToMp4($source, $target, $conversion->audio !== false);
            }
        } catch (Throwable $e) {
            Log::warning('Stream copy failed, encoding instead', [
                'conversion_id' => $conversion->id,
                'exception' => $e->getMessage(),
            ]);

            $disk->delete($newFileName);

            return false;
        }

        // Canceled or deleted while copying: the cancel already set the status.
        if (! $this->shouldContinue()) {
            $disk->delete($newFileName);

            return true;
        }

        Log::info('Copied streams without encoding', ['conversion_id' => $conversion->id]);

        $this->finishWithOutput($conversion, $newFileName);

        return true;
    }

    private function shouldContinue(): bool
    {
        $conversion = Conversion::find($this->conversionId);

        return $conversion && $conversion->status !== ConversionStatus::CANCELED;
    }

    private function format(Conversion $conversion): DefaultAudio
    {
        return $conversion->audio_only
            ? new Mp3
            : new H264Format(QualityTier::from($conversion->quality_tier), $conversion->encoding_mode ?? EncodingMode::Fast);
    }

    /**
     * Options that go in front of the source's "-i".
     *
     * @return list<string>
     */
    private function sourceInputArguments(Conversion $conversion): array
    {
        $options = app(MediaGuard::class)->inputOptions();

        if (! empty($conversion->segments)) {
            return MultiSegmentTrimOperation::inputArguments(
                $conversion,
                Storage::disk($conversion->file->disk)->path($conversion->file->filename),
                $options,
            );
        }

        return TrimFilterOperation::seeksSource($conversion)
            ? [...$options, '-ss', PlaybackSpeed::format($conversion->trim_start)]
            : $options;
    }

    /**
     * FFmpeg also reports success for a file without a single frame in it.
     */
    private function hasExpectedStream(Conversion $conversion, string $fileName): bool
    {
        $streams = FFProbe::create([
            'ffprobe.binaries' => config('laravel-ffmpeg.ffprobe.binaries'),
        ])->streams(Storage::disk($conversion->file->disk)->path($fileName));

        return ($conversion->audio_only ? $streams->audios() : $streams->videos())->first() !== null;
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

            Log::info('Starting encoding', [
                'maxSize' => $conversion->max_size,
                'conversionId' => $conversion->id,
            ]);

            $formatOperations = $conversion->getFormatOperations();
            foreach ($formatOperations as $operation) {
                $format = $operation->applyToFormat($format);
            }

            // FFMpeg measures a trimmed audio export against the whole source.
            $sourceDuration = (float) ($conversion->metadata['duration'] ?? 0);
            $selectedDuration = PlaybackSpeed::selectedDuration($conversion, $sourceDuration);
            $progressScale = $conversion->audio_only && $selectedDuration > 0
                ? $sourceDuration / $selectedDuration
                : 1.0;

            $recentProgress = [];
            $lastCheckAt = null;
            $lastPercentage = null;
            // Placed before the source's "-i": FFmpeg reads only local files
            // with the allowed demuxers, also for anything nested in the source.
            if ($format instanceof DefaultVideo) {
                $format->setInitialParameters([
                    ...($format->getInitialParameters() ?? []),
                    ...$this->sourceInputArguments($conversion),
                ]);
            }

            $media->export()
                ->inFormat($format)
                ->onProgress(function ($percentage, $remaining, $rate) use ($conversion, $progressScale, &$recentProgress, &$lastCheckAt, &$lastPercentage) {
                    $percentage = (int) min(100, $percentage * $progressScale);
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

            if (! $this->hasExpectedStream($conversion, $newFileName)) {
                // The jump to the start led past the last readable frame.
                if ($conversion->isSeekable()) {
                    Log::warning('Output is empty, encoding without seeking', ['conversion_id' => $conversion->id]);

                    $conversion->update(['metadata' => [...$conversion->metadata, 'seekable' => false]]);
                    $this->performEncoding($conversion, $this->format($conversion), $newFileName);

                    return;
                }

                Storage::disk($conversion->file->disk)->delete($newFileName);
                $conversion->markFailed(new ConversionFailure(
                    'An dieser Stelle enthält die Datei kein Bild oder keinen Ton. Vielleicht ist sie beschädigt.',
                    'FFmpeg finished, but the output lacks the expected stream.',
                    expected: true,
                ), 'encoding');

                return;
            }

            $outputFileSize = Storage::disk($conversion->file->disk)->size($newFileName);

            Log::info('Encoding completed', [
                'originalSize' => $originalFileSize,
                'outputSize' => $outputFileSize,
                'maxSize' => $conversion->max_size * 1024 * 1024,
            ]);

            $this->finishWithOutput($conversion, $newFileName);
        } catch (Throwable $e) {
            // Half a file is of no use, and the cleanup comes hours later.
            Storage::disk($conversion->file->disk)->delete($newFileName);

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

    /**
     * Swaps the source for the finished output and releases the download.
     */
    private function finishWithOutput(Conversion $conversion, string $newFileName): void
    {
        $oldFileName = $conversion->file->filename;

        $conversion->file->update([
            'filename' => $newFileName,
            'extension' => pathinfo($newFileName, PATHINFO_EXTENSION),
            'size' => Storage::disk($conversion->file->disk)->size($newFileName),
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
    }
}

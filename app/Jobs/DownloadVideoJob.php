<?php

namespace App\Jobs;

use App\Enums\ConversionStatus;
use App\Enums\EncodingMode;
use App\Enums\SubtitleMode;
use App\Enums\SubtitleStatus;
use App\Events\DownloadProgress;
use App\Exceptions\DownloadAbortedException;
use App\Models\Conversion;
use App\Models\File;
use App\Services\Pr0verterYoutubeDl;
use App\Services\ThumbnailService;
use App\Services\UrlGuard;
use App\Support\LiveProgress;
use App\ValueObjects\ConversionFailure;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Throwable;
use YoutubeDl\Entity\Video;
use YoutubeDl\Options;

class DownloadVideoJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use Queueable;

    /**
     * Leaves room after the yt-dlp process limit for merging, moving and
     * thumbnail handling, so a slow download fails with a readable message
     * instead of the worker killing the job.
     */
    private const POST_DOWNLOAD_BUFFER_SECONDS = 120;

    private const PROGRESS_INTERVAL_SECONDS = 1.0;

    private const SUBTITLE_ARGS = [
        '--write-sub',
        '--write-auto-sub',
        '--sub-langs', 'de,en',
        '--convert-subs', 'srt',
        '--sub-format', 'best',
    ];

    public int $timeout;

    public function __construct(public string $conversionId)
    {
        $this->timeout = (int) config('converter.download.timeout') + self::POST_DOWNLOAD_BUFFER_SECONDS;

        // The "downloader" supervisor waits long enough for a running download
        // when Horizon scales workers down; the default one kills it after 60s.
        $this->onQueue('downloader');
    }

    public function uniqueId(): string
    {
        return $this->conversionId;
    }

    public function uniqueFor(): int
    {
        return $this->timeout;
    }

    public function handle(): void
    {
        $conversion = Conversion::find($this->conversionId);

        if ($conversion === null || $conversion->status === ConversionStatus::CANCELED) {
            return;
        }

        // Checked again here: the address a host resolves to can change
        // between the request and the download.
        $urlProblem = app(UrlGuard::class)->check((string) $conversion->url);

        if ($urlProblem !== null) {
            $conversion->markFailed(
                new ConversionFailure($urlProblem, 'URL rejected by UrlGuard before download', expected: true),
                'download',
            );

            return;
        }

        try {
            $conversion->update([
                'status' => ConversionStatus::DOWNLOADING,
            ]);

            $youtubeDl = app('pr0verter-yt-dlp');

            $lastProgressAt = null;
            $aborted = false;
            $mediaTargets = [];

            // Every event is a full snapshot, so the UI never has to merge.
            $snapshot = [
                'progressTarget' => null,
                'percentage' => null,
                'size' => null,
                'speed' => null,
                'eta' => null,
                'totalTime' => null,
                'part' => null,
                'stage' => 'reading_page',
            ];

            $sendSnapshot = static function () use ($conversion, &$snapshot): void {
                $event = new DownloadProgress($conversion->id, ...$snapshot);
                LiveProgress::remember($conversion->id, LiveProgress::DOWNLOAD, $event->broadcastWith());
                $event->send();
            };

            // Before the first percentage arrives yt-dlp reads the page, which
            // can take a while; the UI says so instead of showing nothing.
            $sendSnapshot();

            $youtubeDl->onStage(static function (string $stage) use (&$snapshot, &$aborted, $sendSnapshot): void {
                // "downloading" comes with the progress lines, and reading the
                // page again (subtitles, formats) is no step back for the user.
                if ($aborted || $stage === 'downloading' || $stage === $snapshot['stage'] || $stage === 'reading_page') {
                    return;
                }

                $snapshot['stage'] = $stage;
                $sendSnapshot();
            });

            $youtubeDl->onProgress(function (?string $progressTarget, ?string $percentage = null, ?string $size = null, ?string $speed = null, ?string $eta = null, ?string $totalTime = null) use ($conversion, &$lastProgressAt, &$aborted, &$mediaTargets, &$snapshot, $sendSnapshot): void {
                // The process destructor flushes the pipes once more after an abort.
                if ($aborted) {
                    return;
                }

                $isFinished = $percentage !== null && (float) $percentage >= 100.0;

                // yt-dlp prints several progress lines per second; one update per interval is enough.
                if (! $isFinished && $lastProgressAt !== null && microtime(true) - $lastProgressAt < self::PROGRESS_INTERVAL_SECONDS) {
                    return;
                }

                $lastProgressAt = microtime(true);

                if ($this->isCanceledOrDeleted()) {
                    $aborted = true;

                    throw new DownloadAbortedException('Download aborted for conversion ' . $conversion->id);
                }

                // Subtitle files are tiny and would look like a restart at 0 %.
                if ($progressTarget !== null && self::isSubtitleFile($progressTarget)) {
                    return;
                }

                if ($progressTarget !== null && ! in_array($progressTarget, $mediaTargets, true)) {
                    $mediaTargets[] = $progressTarget;
                }

                $snapshot = [
                    'progressTarget' => $progressTarget,
                    'percentage' => $percentage,
                    'size' => $size,
                    'speed' => $speed,
                    'eta' => $eta,
                    'totalTime' => $totalTime,
                    'part' => $progressTarget !== null ? array_search($progressTarget, $mediaTargets, true) + 1 : null,
                    'stage' => 'downloading',
                ];

                $sendSnapshot();
            });

            $wantsSubs = $conversion->subtitle_mode !== SubtitleMode::None
                && $conversion->audio_only !== true
                && $conversion->raw_download !== true;

            if ($wantsSubs) {
                $youtubeDl->withExtraArgs(self::SUBTITLE_ARGS);
            }

            // only supporting one video for now
            $options = Options::create()
                ->downloadPath(Storage::disk('conversions')->path('/'))
                ->restrictFileNames(true)
                // Named after the conversion: titles (Facebook captions) can
                // exceed the file system's name limit ("[Errno 36]").
                ->output($conversion->id . '.%(ext)s')
                ->continue(true)
                ->noPlaylist()
                ->ffmpegLocation(config('laravel-ffmpeg.binaries'))
                ->cookies(config('converter.cookies.file'))
                ->cleanupMetadata(true)
                ->maxDownloads(1)
                ->maxFileSize((string) config('converter.download.max_filesize'))
                ->url($conversion->url);

            if ($conversion->raw_download === true) {
                // Raw download: best available quality, no container forced.
                $options = $options->format('bestvideo*+bestaudio/best');
            } elseif ($conversion->audio_only === true) {
                $options = $options->format('bestaudio/best')
                    ->extractAudio(true)
                    ->audioFormat('mp3')
                    ->audioQuality(0);
            } else {
                $options = $options->format(
                    'bestvideo[ext=mp4]+bestaudio[ext=m4a]/bestvideo+bestaudio/best[ext=mp4]/best'
                );

                $sort = ($conversion->encoding_mode ?? EncodingMode::Fast)->downloadSort();

                if ($sort !== null) {
                    $options = $options->formatSort($sort);
                }
            }

            $startedAt = microtime(true);
            $video = $youtubeDl->download($options)->getVideos()[0] ?? null;

            if ($this->shouldRetryWithoutCookies($video, $options, microtime(true) - $startedAt)) {
                // Rotated or flagged account cookies make YouTube hand out
                // fewer formats than an anonymous request gets.
                if ($wantsSubs) {
                    $youtubeDl->withExtraArgs(self::SUBTITLE_ARGS);
                }

                $retry = $youtubeDl->download($options->cookies(null))->getVideos()[0] ?? null;
                $retrySucceeded = $retry !== null && $retry->getError() === null;

                Log::info('Retried download without cookies', [
                    'conversion_id' => $conversion->id,
                    'succeeded' => $retrySucceeded,
                    'error' => $retry?->getError(),
                ]);

                if ($retrySucceeded) {
                    $video = $retry;
                }
            }

            if ($video === null || $video->getError() !== null) {
                $conversion->markFailed(
                    $video === null
                        ? new ConversionFailure('Unter dieser URL wurde kein Video gefunden.', 'yt-dlp returned no video', expected: true)
                        : ConversionFailure::fromDownloadError($video->getError()),
                    'download',
                );

                return;
            }

            if ($this->isCanceledOrDeleted()) {
                \Illuminate\Support\Facades\File::delete($video->getFile()->getPathname());

                return;
            }

            if ($wantsSubs && $video !== null) {
                $videoPath = $video->getFile()->getPathname();
                $subPath = $youtubeDl->resolveSubtitlePath($videoPath);
                $storedSubtitlePath = $subPath !== null
                    ? $this->moveSubtitleToConversionsDisk($conversion, $subPath)
                    : null;

                $conversion->update([
                    'subtitle_path' => $storedSubtitlePath,
                    'subtitle_status' => match (true) {
                        $storedSubtitlePath === null => SubtitleStatus::Unavailable,
                        $conversion->subtitle_mode === SubtitleMode::Soft => SubtitleStatus::Embedded,
                        $conversion->subtitle_mode === SubtitleMode::Burn => SubtitleStatus::Burnt,
                    },
                ]);
            }

            $fileName = Str::uuid()->toString() . '.' . $video->getFile()->getExtension();
            $exists = Storage::disk('conversions')->exists($video->getFile()->getFilename());

            $videoFullPath = $video->getFile()->getPathname();
            $moved = \Illuminate\Support\Facades\File::move($videoFullPath, Storage::disk('conversions')->path($fileName));

            if (! $exists || ! $moved) {
                $conversion->markFailed(new ConversionFailure(
                    'Die heruntergeladene Datei konnte nicht übernommen werden.',
                    'Moving ' . $videoFullPath . ' failed (exists: ' . var_export($exists, true) . ', moved: ' . var_export($moved, true) . ')',
                ), 'download');

                return;
            }

            $file = File::create([
                'filename' => $fileName,
                'disk' => 'conversions',
                'mime_type' => Storage::disk('conversions')->mimeType($fileName),
                'size' => Storage::disk('conversions')->size($fileName),
                'extension' => pathinfo($fileName, PATHINFO_EXTENSION),
                'session_id' => $conversion->session_id,
            ]);

            $conversion->update([
                'file_id' => $file->id,
                'status' => ConversionStatus::PREPARING,
            ]);

            if ($conversion->audio_only === false) {
                $thumbnailPath = app(Pr0verterYoutubeDl::class)->getThumbnailPath($videoFullPath);
                if ($thumbnailPath !== null) {
                    app(ThumbnailService::class)->storeFromYoutubeDl($conversion, $thumbnailPath);
                }
            }

            ConversionJob::dispatch($conversion->id)->onQueue('converter');
        } catch (Throwable $th) {
            // Canceled by the user or deleted meanwhile (new upload in the same
            // session, cleanup, expired session): nothing left to report.
            if ($th instanceof DownloadAbortedException || $this->isCanceledOrDeleted()) {
                return;
            }

            $timedOut = $th instanceof ProcessTimedOutException;

            // The raw exception text can hold commands and server paths, so
            // the user only gets a readable message; the rest goes to details.
            $conversion->markFailed(ConversionFailure::fromException(
                $th,
                $timedOut
                    ? 'Der Download hat länger als ' . $this->downloadTimeoutLabel() . ' gedauert und wurde abgebrochen.'
                    : ConversionFailure::GENERIC_DOWNLOAD_MESSAGE,
                expected: $timedOut,
            ), 'download', $th);

            // Errors yt-dlp prints are handled above; this is unexpected.
            if (! $timedOut) {
                report($th);
            }
        }
    }

    /**
     * Runs when the worker gives up on the job (timeout, killed worker picked
     * up again, max attempts) so the conversion does not hang in "downloading".
     */
    public function failed(?Throwable $exception): void
    {
        // The worker reports the exception itself, so it is only recorded here.
        Conversion::whereKey($this->conversionId)
            ->whereIn('status', [ConversionStatus::PENDING, ConversionStatus::DOWNLOADING])
            ->first()
            ?->markFailed(new ConversionFailure(
                'Der Download hat zu lange gedauert oder wurde unterbrochen.',
                $exception !== null ? ConversionFailure::describe($exception) : null,
            ), 'worker');
    }

    private static function isSubtitleFile(string $fileName): bool
    {
        return preg_match('/\.(vtt|srt|ass|ssa|ttml|lrc|json3|srv\d)$/i', $fileName) === 1;
    }

    private function shouldRetryWithoutCookies(?Video $video, Options $options, float $elapsedSeconds): bool
    {
        $error = $video?->getError();

        // The format check fails within seconds. A slow first attempt would
        // leave the retry too little of the job's timeout.
        return $error !== null
            && $elapsedSeconds < self::POST_DOWNLOAD_BUFFER_SECONDS / 2
            && ($options->toArray()['cookies'] ?? null) !== null
            && str_contains($error, 'Requested format is not available');
    }

    private function downloadTimeoutLabel(): string
    {
        $seconds = (int) config('converter.download.timeout');

        return $seconds % 60 === 0
            ? ($seconds / 60) . ' Minuten'
            : $seconds . ' Sekunden';
    }

    private function isCanceledOrDeleted(): bool
    {
        $status = Conversion::whereKey($this->conversionId)->first(['status'])?->status;

        return $status === null || $status === ConversionStatus::CANCELED;
    }

    private function moveSubtitleToConversionsDisk(Conversion $conversion, string $subPath): string
    {
        $disk = Storage::disk('conversions');
        $lang = $this->extractSubtitleLanguage($subPath);
        $relativeTarget = 'subs/' . $conversion->id . ($lang !== null ? '.' . $lang : '') . '.srt';
        $disk->makeDirectory('subs');

        $absoluteSource = str_starts_with($subPath, '/')
            ? $subPath
            : $disk->path($subPath);
        $absoluteTarget = $disk->path($relativeTarget);

        if ($absoluteSource === $absoluteTarget) {
            return $relativeTarget;
        }

        if (! \Illuminate\Support\Facades\File::exists($absoluteSource)) {
            return $subPath;
        }

        $moved = \Illuminate\Support\Facades\File::move($absoluteSource, $absoluteTarget);

        return $moved ? $relativeTarget : $subPath;
    }

    private function extractSubtitleLanguage(string $subPath): ?string
    {
        $baseName = pathinfo($subPath, PATHINFO_FILENAME);
        $parts = explode('.', $baseName);
        $candidate = end($parts);

        if ($candidate !== false && preg_match('/^[a-z]{2}$/i', $candidate) === 1) {
            return strtolower($candidate);
        }

        return null;
    }
}

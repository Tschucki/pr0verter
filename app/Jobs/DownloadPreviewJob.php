<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Exceptions\DownloadAbortedException;
use App\Services\MediaGuard;
use App\Services\UrlGuard;
use App\Support\LinkPreview;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use YoutubeDl\Options;

/**
 * Downloads a small version of a linked video for the trim preview. The
 * conversion downloads the full quality on its own later.
 */
class DownloadPreviewJob implements ShouldQueue
{
    use Queueable;

    private const FAILURE_MESSAGE = 'Für diesen Link gibt es keine Vorschau. Du kannst die Zeiten trotzdem von Hand eintragen.';

    /**
     * H.264 first, because every browser plays it.
     */
    private const FORMAT = 'best[height<=640][vcodec^=avc1][acodec!=none]'
        . '/bestvideo[height<=640][vcodec^=avc1]+bestaudio[ext=m4a]'
        . '/best[height<=640]/bestvideo[height<=640]+bestaudio/best/bestaudio';

    public int $timeout;

    public function __construct(
        public string $previewId,
        public string $sessionId,
        public string $url,
    ) {
        $this->timeout = (int) config('converter.preview.timeout') + 30;

        // Not "downloader": previews must not keep conversions waiting.
        $this->onQueue('previews');
    }

    public function handle(): void
    {
        if (! LinkPreview::isCurrent($this->sessionId, $this->previewId)) {
            return;
        }

        // Checked again here: the address a host resolves to can change
        // between the request and the download.
        if (app(UrlGuard::class)->check($this->url) !== null) {
            LinkPreview::failed($this->sessionId, $this->previewId, self::FAILURE_MESSAGE);

            return;
        }

        $disk = Storage::disk('conversions');
        $disk->makeDirectory(LinkPreview::DIRECTORY);

        $file = null;

        try {
            $file = $this->download($disk->path(LinkPreview::DIRECTORY));
        } catch (Throwable $e) {
            // No preview is no error for the user: the conversion may still work.
            Log::info('Link preview failed', [
                'host' => parse_url($this->url, PHP_URL_HOST),
                'exception' => $e->getMessage(),
            ]);
        }

        $isPlayable = $file !== null && app(MediaGuard::class)->isAllowedMedia($disk->path($file));

        if (! LinkPreview::isCurrent($this->sessionId, $this->previewId) || ! $isPlayable) {
            LinkPreview::deleteFiles($this->previewId);
        }

        if (! LinkPreview::isCurrent($this->sessionId, $this->previewId)) {
            return;
        }

        if (! $isPlayable) {
            LinkPreview::failed($this->sessionId, $this->previewId, self::FAILURE_MESSAGE);

            return;
        }

        LinkPreview::deleteFiles($this->previewId, except: $file);
        LinkPreview::ready($this->sessionId, $this->previewId, $file);
    }

    public function failed(?Throwable $exception): void
    {
        LinkPreview::deleteFiles($this->previewId);

        if (LinkPreview::isCurrent($this->sessionId, $this->previewId)) {
            LinkPreview::failed($this->sessionId, $this->previewId, self::FAILURE_MESSAGE);
        }
    }

    /**
     * @return string|null Path of the video on the conversions disk.
     */
    private function download(string $directory): ?string
    {
        $checkedAt = 0.0;
        $isAborted = false;

        // A copy, because the shared instance keeps the callbacks of the
        // conversion this worker downloaded last.
        $youtubeDl = (clone app('pr0verter-yt-dlp'))
            ->setTimeout((float) config('converter.preview.timeout'))
            ->onProgress(function () use (&$checkedAt, &$isAborted): void {
                // The process flushes its output once more after an abort.
                if ($isAborted || microtime(true) - $checkedAt < 1.0) {
                    return;
                }

                $checkedAt = microtime(true);

                // Leaves the worker to the preview the user is waiting for now.
                if (! LinkPreview::isCurrent($this->sessionId, $this->previewId)) {
                    $isAborted = true;

                    throw new DownloadAbortedException('Preview replaced: ' . $this->previewId);
                }
            })
            ->onStage(static function (): void {});

        $video = $youtubeDl->download(
            Options::create()
                ->downloadPath($directory)
                ->restrictFileNames(true)
                ->output($this->previewId . '.%(ext)s')
                ->noPlaylist()
                ->ffmpegLocation(config('laravel-ffmpeg.binaries'))
                ->cookies(config('converter.cookies.file'))
                ->cleanupMetadata(true)
                ->maxDownloads(1)
                ->maxFileSize((string) config('converter.preview.max_filesize'))
                ->format(self::FORMAT)
                ->url($this->url)
        )->getVideos()[0] ?? null;

        if ($video === null || $video->getError() !== null) {
            return null;
        }

        return LinkPreview::DIRECTORY . '/' . $video->getFile()->getFilename();
    }
}

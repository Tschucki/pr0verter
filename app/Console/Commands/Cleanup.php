<?php

namespace App\Console\Commands;

use App\Models\Conversion;
use App\Models\File;
use App\Support\LinkPreview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ProtoneMedia\LaravelFFMpeg\Support\FFMpeg;
use Throwable;

class Cleanup extends Command
{
    public const int ORPHAN_GRACE_HOURS = 2;

    protected $signature = 'app:cleanup';

    protected $description = 'Command description';

    /**
     * "<uuid>.mp4", "<uuid>_converted.mp4" and "<uuid>.f137.mp4.part" all map to "<uuid>".
     */
    public static function baseName(string $fileName): string
    {
        $base = Str::before(basename($fileName), '.');

        return (string) preg_replace('/[-_]converted$/', '', $base);
    }

    public function handle(): void
    {
        $this->info('Starting cleanup');

        $files = File::where('created_at', '<', now()->subHours(2))->get();

        // Conversions go first: deleting a file cascades to its conversions in the
        // database, which skips the observer and orphans the statistic row.
        $conversions = Conversion::where('created_at', '<', now()->subHours(2))
            ->orWhereIn('file_id', $files->modelKeys())
            ->get();

        $this->info('Deleting ' . $conversions->count() . ' conversions');

        $this->withProgressBar($conversions, function ($conversion) {
            $conversion->delete();
        });

        $this->info("\nDeleting " . $files->count() . ' files');

        $this->withProgressBar($files, function ($file) {
            // local file deletion runs in the observer
            $file->delete();
        });

        $this->info("\nScanning local disk for orphaned files");

        $localFiles = collect(Storage::disk('conversions')->files());

        $this->info('Found ' . $localFiles->count() . ' files');

        $knownBaseNames = File::query()
            ->pluck('filename')
            ->map(fn (string $fileName): string => self::baseName($fileName))
            ->flip();
        $graceCutoff = now()->subHours(self::ORPHAN_GRACE_HOURS)->timestamp;
        $disk = Storage::disk('conversions');

        $orphanedFiles = $localFiles->filter(function (string $fileName) use ($knownBaseNames, $graceCutoff, $disk): bool {
            // A running encode writes "<uuid>_converted.mp4" (or "<uuid>.mp4"/".mp3")
            // while the row still holds the input name, so match on the base name.
            if ($knownBaseNames->has(self::baseName($fileName))) {
                return false;
            }

            // Downloads write files before their row exists. Leave anything recent alone.
            try {
                return $disk->lastModified($fileName) < $graceCutoff;
            } catch (Throwable) {
                return false;
            }
        });

        $this->info('Deleting ' . $orphanedFiles->count() . ' orphaned files');

        $this->withProgressBar($orphanedFiles, function ($fileName) {
            Storage::disk('conversions')->delete($fileName);
        });

        $staleFiles = collect([...$disk->files(LinkPreview::DIRECTORY), ...$disk->files('subs')])->filter(
            static fn (string $path): bool => $disk->lastModified($path) < now()->subHours(LinkPreview::TTL_HOURS)->timestamp
        );

        $this->info("\nDeleting " . $staleFiles->count() . ' link previews and subtitles');

        $staleFiles->each(static fn (string $path): bool => $disk->delete($path));

        $this->info("\nDeleting weekly report PNGs older than 30 days");

        $reportFiles = collect(Storage::disk('local')->files('weekly-reports'));
        $staleReports = $reportFiles->filter(function (string $path): bool {
            $mtime = Storage::disk('local')->lastModified($path);

            return $mtime !== null && $mtime < now()->subDays(30)->timestamp;
        });

        $this->info('Found ' . $staleReports->count() . ' stale reports');

        $this->withProgressBar($staleReports, function (string $path): void {
            Storage::disk('local')->delete($path);
        });

        $this->info("\nCleanup FFmpeg temp files");

        FFMpeg::cleanupTemporaryFiles();

        $this->info('Cleanup done');
    }
}

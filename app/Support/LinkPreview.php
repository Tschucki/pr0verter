<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The small copy of a linked video that the trim preview plays. A session has
 * one at a time; it only lives in the cache and as a file, which the hourly
 * cleanup removes.
 */
final class LinkPreview
{
    public const DIRECTORY = 'previews';

    public const PENDING = 'pending';

    public const READY = 'ready';

    public const FAILED = 'failed';

    public const TTL_HOURS = 2;

    /**
     * Replaces the session's previous preview.
     */
    public static function start(string $sessionId): string
    {
        self::deleteFiles(self::get($sessionId)['id'] ?? null);

        $id = (string) Str::uuid();
        self::put($sessionId, ['id' => $id, 'status' => self::PENDING]);

        return $id;
    }

    /**
     * @return array{id: string, status: string, file?: string, message?: string}|null
     */
    public static function get(string $sessionId): ?array
    {
        $state = Cache::get(self::key($sessionId));

        return is_array($state) ? $state : null;
    }

    /**
     * False when the user already asked for another preview.
     */
    public static function isCurrent(string $sessionId, string $id): bool
    {
        return (self::get($sessionId)['id'] ?? null) === $id;
    }

    public static function ready(string $sessionId, string $id, string $file): void
    {
        self::put($sessionId, ['id' => $id, 'status' => self::READY, 'file' => $file]);
    }

    public static function failed(string $sessionId, string $id, string $message): void
    {
        self::put($sessionId, ['id' => $id, 'status' => self::FAILED, 'message' => $message]);
    }

    /**
     * yt-dlp leaves partial files, thumbnails and metadata next to the video.
     */
    public static function deleteFiles(?string $id, ?string $except = null): void
    {
        if ($id === null) {
            return;
        }

        $disk = Storage::disk('conversions');

        foreach ($disk->files(self::DIRECTORY) as $file) {
            if ($file !== $except && str_starts_with(basename($file), $id . '.')) {
                $disk->delete($file);
            }
        }
    }

    /**
     * @param  array<string, string>  $state
     */
    private static function put(string $sessionId, array $state): void
    {
        Cache::put(self::key($sessionId), $state, now()->addHours(self::TTL_HOURS));
    }

    private static function key(string $sessionId): string
    {
        return 'link-preview:' . hash('sha256', $sessionId);
    }
}

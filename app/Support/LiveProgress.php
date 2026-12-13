<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The last progress event of a running conversion. Events only exist in
 * transit, so without this a reload shows an empty step until the next one.
 */
final class LiveProgress
{
    public const DOWNLOAD = 'download';

    public const ENCODING = 'encoding';

    private const TTL_SECONDS = 900;

    /**
     * @param  array<string, mixed>  $payload  What the matching event broadcasts.
     */
    public static function remember(string $conversionId, string $kind, array $payload): void
    {
        // Progress is a nicety: a cache outage must not break the job.
        try {
            Cache::put(self::key($conversionId, $kind), $payload, self::TTL_SECONDS);
        } catch (Throwable) {
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function get(string $conversionId, string $kind): ?array
    {
        try {
            $payload = Cache::get(self::key($conversionId, $kind));
        } catch (Throwable) {
            return null;
        }

        return is_array($payload) ? $payload : null;
    }

    public static function forget(string $conversionId): void
    {
        try {
            Cache::deleteMultiple([
                self::key($conversionId, self::DOWNLOAD),
                self::key($conversionId, self::ENCODING),
            ]);
        } catch (Throwable) {
        }
    }

    private static function key(string $conversionId, string $kind): string
    {
        return 'live-progress:' . $kind . ':' . $conversionId;
    }
}

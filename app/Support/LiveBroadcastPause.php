<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Per worker process: after a failed live broadcast, further ones are skipped
 * for a short while (see DispatchesLive).
 */
final class LiveBroadcastPause
{
    public const SECONDS = 30;

    private static float $until = 0.0;

    public static function active(): bool
    {
        return microtime(true) < self::$until;
    }

    public static function start(): void
    {
        self::$until = microtime(true) + self::SECONDS;
    }

    public static function reset(): void
    {
        self::$until = 0.0;
    }
}

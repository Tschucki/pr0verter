<?php

declare(strict_types=1);

namespace App\Events\Concerns;

use App\Support\LiveBroadcastPause;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * For events sent straight to Reverb (ShouldBroadcastNow) from inside a job or
 * request: a WebSocket outage must not turn into a failed conversion, so a
 * failed broadcast is logged and dropped. The next event brings the UI back.
 * After a failure the process stops trying for a moment, so a dead Reverb
 * costs one timeout and one log line, not one per progress tick.
 */
trait DispatchesLive
{
    public static function dispatch(mixed ...$arguments): mixed
    {
        // Same as Laravel's Dispatchable::dispatch(), which builds the event the same way.
        // @phpstan-ignore new.static
        return (new static(...$arguments))->send();
    }

    public function send(): mixed
    {
        if (LiveBroadcastPause::active()) {
            return null;
        }

        try {
            return event($this);
        } catch (Throwable $exception) {
            LiveBroadcastPause::start();

            Log::warning('Live broadcast failed, pausing live events', [
                'event' => static::class,
                'exception' => $exception->getMessage(),
                'pause_seconds' => LiveBroadcastPause::SECONDS,
            ]);

            return null;
        }
    }
}

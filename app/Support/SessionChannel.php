<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Name of the broadcast channel of a session.
 *
 * Derived from the session ID with the app key, so the browser can subscribe
 * without ever seeing its session ID: that stays in the HttpOnly cookie,
 * where page scripts cannot read it.
 */
final class SessionChannel
{
    public static function name(string $sessionId): string
    {
        return 'session.' . hash_hmac('sha256', 'broadcast-channel|' . $sessionId, (string) config('app.key'));
    }
}

<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Key for rate limits per visitor.
 *
 * An IPv6 connection usually owns a whole /64 network and can switch
 * addresses within it at will, so IPv6 clients are counted per /64.
 */
final class ClientNetwork
{
    public static function key(Request $request): string
    {
        return self::fromIp((string) $request->ip());
    }

    public static function fromIp(string $ip): string
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
            return $ip;
        }

        $packed = inet_pton($ip);

        if ($packed === false) {
            return $ip;
        }

        return inet_ntop(substr($packed, 0, 8) . str_repeat("\0", 8)) . '/64';
    }
}

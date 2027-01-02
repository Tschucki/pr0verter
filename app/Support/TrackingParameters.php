<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Removes the parameters that share buttons add to a video URL.
 *
 * Instagram's "igsh" and YouTube's "si" lead back to the account that shared
 * the link. The URL is stored and can become public as the source of a video,
 * so they must be gone before that.
 */
final class TrackingParameters
{
    /**
     * Only these parameters survive on the big platforms, so a tracker they
     * invent tomorrow is dropped as well. An empty list means that the path
     * alone names the video.
     *
     * @var array<string, list<string>>
     */
    private const ALLOWED_BY_PLATFORM = [
        'instagram.com' => ['img_index'],
        'youtube.com' => ['v', 'list', 't', 'start', 'end', 'channel', 'search_query', 'q', 'sp'],
        'youtube-nocookie.com' => ['v', 'list', 't', 'start', 'end', 'channel'],
        'youtu.be' => ['list', 't'],
        'tiktok.com' => [],
        'twitter.com' => [],
        'x.com' => [],
        'facebook.com' => ['v', 'video_id', 'story_fbid', 'id', 'fbid', 'multi_permalinks', 'href', 'u'],
        'reddit.com' => ['url'],
    ];

    /**
     * Everywhere else a parameter may name the video or sign the URL, so only
     * well-known trackers go.
     *
     * @var list<string>
     */
    private const TRACKERS = [
        'fbclid', 'igsh', 'igshid', 'mibextid',
        'gclid', 'gbraid', 'wbraid', 'dclid', '_ga', '_gl',
        'msclkid', 'ttclid', 'twclid', 'yclid',
        'mc_cid', 'mc_eid', 'ref_src',
    ];

    public static function strip(string $url): string
    {
        $host = parse_url($url, PHP_URL_HOST);

        if (! is_string($host) || preg_match('/^([^?#]*)\?([^#]*)(.*)$/s', $url, $parts) !== 1) {
            return $url;
        }

        [, $base, $query, $fragment] = $parts;

        $platform = self::platform($host);
        $pairs = explode('&', $query);
        $names = array_map(self::name(...), $pairs);

        // A playlist can belong to the person sharing the video, and only the
        // video is downloaded anyway.
        $dropPlaylist = $platform === 'youtu.be' || in_array('v', $names, true);

        // The remaining pairs stay byte for byte: re-encoding breaks signed URLs.
        $kept = array_filter($pairs, static fn (string $pair, int $index): bool => match (true) {
            $platform === null => ! self::isTracker($names[$index]),
            $names[$index] === 'list' && $dropPlaylist => false,
            default => in_array($names[$index], self::ALLOWED_BY_PLATFORM[$platform], true),
        }, ARRAY_FILTER_USE_BOTH);

        return $base . ($kept === [] ? '' : '?' . implode('&', $kept)) . $fragment;
    }

    private static function platform(string $host): ?string
    {
        $host = preg_replace('/^(?:www|m|mobile|music|web|vm|vt|old|new|[a-z]{2}-[a-z]{2})\./', '', strtolower(rtrim($host, '.')));

        return isset(self::ALLOWED_BY_PLATFORM[$host]) ? $host : null;
    }

    private static function name(string $pair): string
    {
        return strtolower(urldecode(explode('=', $pair, 2)[0]));
    }

    private static function isTracker(string $name): bool
    {
        return str_starts_with($name, 'utm_') || in_array($name, self::TRACKERS, true);
    }
}

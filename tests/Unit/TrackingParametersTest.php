<?php

declare(strict_types=1);

use App\Support\TrackingParameters;

it('removes what leads back to the person sharing the link', function (string $url, string $expected): void {
    expect(TrackingParameters::strip($url))->toBe($expected)
        ->and(TrackingParameters::strip($expected))->toBe($expected);
})->with([
    'instagram reel' => ['https://www.instagram.com/reel/DAbc123/?igsh=MWQ1ZGUxMzBkMA==', 'https://www.instagram.com/reel/DAbc123/'],
    'instagram post' => ['https://www.instagram.com/p/DAbc123/?utm_source=ig_web_copy_link&img_index=2&igsh=abc', 'https://www.instagram.com/p/DAbc123/?img_index=2'],
    'instagram unknown tracker' => ['https://instagram.com/reel/DAbc123?future_id=42', 'https://instagram.com/reel/DAbc123'],
    'youtube short link' => ['https://youtu.be/dQw4w9WgXcQ?si=AbCdEf123&t=42', 'https://youtu.be/dQw4w9WgXcQ?t=42'],
    'youtube watch' => ['https://www.youtube.com/watch?si=AbC&v=dQw4w9WgXcQ&pp=ygU&t=42s&feature=shared', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ&t=42s'],
    'youtube shorts' => ['https://youtube.com/shorts/dQw4w9WgXcQ?si=AbC', 'https://youtube.com/shorts/dQw4w9WgXcQ'],
    'youtube music' => ['https://music.youtube.com/watch?v=dQw4w9WgXcQ&si=AbC', 'https://music.youtube.com/watch?v=dQw4w9WgXcQ'],
    'youtube escaped ampersand' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&amp;si=AbC', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'youtube video in a playlist' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=PL123&index=3', 'https://www.youtube.com/watch?v=dQw4w9WgXcQ'],
    'youtube short link in a playlist' => ['https://youtu.be/dQw4w9WgXcQ?list=PL123', 'https://youtu.be/dQw4w9WgXcQ'],
    'youtube playlist' => ['https://www.youtube.com/playlist?list=PL123&si=AbC', 'https://www.youtube.com/playlist?list=PL123'],
    'youtube search' => ['https://www.youtube.com/results?search_query=cats&sp=EgIQAg%253D%253D&si=AbC', 'https://www.youtube.com/results?search_query=cats&sp=EgIQAg%253D%253D'],
    'upper case' => ['https://WWW.YouTube.com/watch?v=dQw4w9WgXcQ&SI=AbC', 'https://WWW.YouTube.com/watch?v=dQw4w9WgXcQ'],
    'tiktok' => ['https://www.tiktok.com/@user/video/123?_r=1&_t=ZN-abc&sec_user_id=MS4', 'https://www.tiktok.com/@user/video/123'],
    'x' => ['https://x.com/user/status/123?s=46&t=AbC', 'https://x.com/user/status/123'],
    'facebook' => ['https://www.facebook.com/watch/?v=123&mibextid=abc&rdid=def&__cft__[0]=xyz', 'https://www.facebook.com/watch/?v=123'],
    'reddit' => ['https://www.reddit.com/r/a/comments/b/c/?share_id=abc&utm_name=iossmf', 'https://www.reddit.com/r/a/comments/b/c/'],
    'facebook link warning' => ['https://www.facebook.com/flx/warn/?u=https%3A%2F%2Fexample.com%2Fv&h=abc', 'https://www.facebook.com/flx/warn/?u=https%3A%2F%2Fexample.com%2Fv'],
    'fragment' => ['https://www.instagram.com/reel/DAbc123/?igsh=abc#top', 'https://www.instagram.com/reel/DAbc123/#top'],
]);

it('keeps everything a download may need on other sites', function (string $url, string $expected): void {
    expect(TrackingParameters::strip($url))->toBe($expected);
})->with([
    'signed url' => [
        'https://cdn.example/v.mp4?b=%2f+x&utm_source=a&a=1&a=2&si=sig%3D%3D&empty=',
        'https://cdn.example/v.mp4?b=%2f+x&a=1&a=2&si=sig%3D%3D&empty=',
    ],
    'lookalike host' => ['https://notyoutube.com/watch?v=1&si=2', 'https://notyoutube.com/watch?v=1&si=2'],
    'no query' => ['https://example.com/v.mp4#t=10', 'https://example.com/v.mp4#t=10'],
    'question mark in the fragment' => ['https://example.com/#/v?utm_source=a', 'https://example.com/#/v?utm_source=a'],
    'not a url' => ['watch?utm_source=a', 'watch?utm_source=a'],
]);

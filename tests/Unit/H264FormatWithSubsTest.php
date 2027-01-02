<?php

declare(strict_types=1);

use App\Conversion\Formats\H264FormatWithSubs;
use App\Enums\QualityTier;

it('reads the subtitles as an input of their own before the video', function () {
    $format = new H264FormatWithSubs(QualityTier::FULL_HD, '/abs/path/clip.de.srt');

    // Initial parameters end up before the video's "-i". As an extra parameter
    // the input would follow output options, which FFmpeg rejects.
    expect($format->getInitialParameters())->toBe([
        '-protocol_whitelist', 'file',
        '-f', 'srt',
        '-i', '/abs/path/clip.de.srt',
    ])->and($format->getExtraParams())->not->toContain('-i');
});

it('maps the video from the second and the subtitles from the first input', function () {
    $params = implode(' ', (new H264FormatWithSubs(QualityTier::FULL_HD, '/abs/clip.srt'))->getExtraParams());

    expect($params)->toContain('-map 1:V:0 -map 1:a:0? -map 0:s:0 -c:s mov_text');
});

it('names the language of the subtitles', function (string $file, string $language) {
    $format = new H264FormatWithSubs(QualityTier::FULL_HD, $file);

    expect($format->getExtraParams())->toContain('language=' . $language);
})->with([
    ['/abs/clip.de.srt', 'ger'],
    ['/abs/clip.en.srt', 'eng'],
    ['/abs/clip.srt', 'und'],
]);

it('still includes base x264 params from parent', function () {
    $format = new H264FormatWithSubs(QualityTier::FULL_HD, '/abs/path/clip.srt');

    expect($format->getExtraParams())->toContain('-preset', 'veryfast', '-pix_fmt', 'yuv420p');
});

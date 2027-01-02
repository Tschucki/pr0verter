<?php

declare(strict_types=1);

namespace App\Conversion\Formats;

use App\Enums\EncodingMode;
use App\Enums\QualityTier;

/**
 * The subtitle file is the first input and the video the second one: PHP-FFMpeg
 * puts initial parameters before the video's "-i" and everything else behind
 * it, and FFmpeg rejects an input that follows output options.
 */
final class H264FormatWithSubs extends H264Format
{
    private const LANGUAGES = [
        'de' => 'ger',
        'en' => 'eng',
    ];

    /**
     * @param  bool  $mapsStreams  False when a filter graph picks the streams.
     */
    public function __construct(
        QualityTier $qualityTier,
        private readonly string $subtitlePath,
        private readonly bool $mapsStreams = true,
        EncodingMode $encodingMode = EncodingMode::Fast,
    ) {
        parent::__construct($qualityTier, $encodingMode);

        $this->setInitialParameters([
            '-protocol_whitelist', 'file',
            '-f', 'srt',
            '-i', $subtitlePath,
        ]);
    }

    public function getExtraParams(): array
    {
        return array_merge(parent::getExtraParams(), [
            ...($this->mapsStreams ? ['-map', '1:V:0', '-map', '1:a:0?', '-map', '0:s:0'] : []),
            '-c:s', 'mov_text',
            '-metadata:s:s:0', 'language=' . $this->language(),
        ]);
    }

    /**
     * Downloaded subtitles are named "<conversion>.<language>.srt".
     */
    private function language(): string
    {
        $code = pathinfo(pathinfo($this->subtitlePath, PATHINFO_FILENAME), PATHINFO_EXTENSION);

        return self::LANGUAGES[strtolower($code)] ?? 'und';
    }
}

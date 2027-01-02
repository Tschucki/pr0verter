<?php

declare(strict_types=1);

namespace App\Conversion\Formats;

use App\Enums\EncodingMode;
use App\Enums\QualityTier;
use FFMpeg\Format\Video\X264;

class H264Format extends X264
{
    private QualityTier $qualityTier;

    private string $preset;

    private bool $isLongVideo = false;

    public function __construct(
        QualityTier $qualityTier,
        private readonly EncodingMode $encodingMode = EncodingMode::Fast,
    ) {
        parent::__construct();
        $this->qualityTier = $qualityTier;

        $this->audioCodec = 'aac';

        $this->setAudioKiloBitrate($qualityTier->getAudioBitrate());
        $this->useConstantQuality();
    }

    /**
     * Call before choosing the quality or the bitrate.
     */
    public function setLongVideo(bool $isLongVideo): void
    {
        $this->isLongVideo = $isLongVideo;
    }

    /**
     * One pass that spends as many bits as the picture needs.
     *
     * @param  int|null  $maxKiloBitrate  Hard limit for the bitrate. The buffer
     *                                    comes on top once per video.
     * @param  bool  $detailedSource  The source has a high bitrate.
     */
    public function useConstantQuality(?int $maxKiloBitrate = null, int $bufferKiloBits = 0, bool $detailedSource = false): void
    {
        $settings = $this->encodingMode->encoderSettings($detailedSource, $this->isLongVideo);

        $this->preset = $settings['preset'];
        // Without a bitrate PHP-FFMpeg leaves out "-b:v" and runs one pass.
        $this->setKiloBitrate(0);
        $this->setAdditionalParameters([
            ...$settings['overrides'],
            '-crf', (string) $settings['crf'],
            ...($maxKiloBitrate !== null
                ? ['-maxrate', $maxKiloBitrate . 'k', '-bufsize', $bufferKiloBits . 'k']
                : []),
        ]);
    }

    /**
     * Two passes that hit a given bitrate, for a file size limit. Bits are
     * scarce here, so the fast mode does not save on the encoder either.
     */
    public function useTargetBitrate(int $kiloBitrate): void
    {
        $settings = $this->encodingMode === EncodingMode::Best
            ? $this->encodingMode->encoderSettings(true, $this->isLongVideo)
            : ['preset' => 'medium', 'overrides' => []];

        $this->preset = $settings['preset'];
        $this->setKiloBitrate($kiloBitrate);
        $this->setPasses(2);
        $this->setAdditionalParameters($settings['overrides']);
    }

    public function getEncodingMode(): EncodingMode
    {
        return $this->encodingMode;
    }

    public function getQualityTier(): QualityTier
    {
        return $this->qualityTier;
    }

    public function getExtraParams(): array
    {
        return array_merge(parent::getExtraParams(), [
            '-preset', $this->preset,
            '-profile:v', 'main',
            '-level', '4.1',
            '-pix_fmt', 'yuv420p',
            // FFmpeg 8 otherwise keeps the full range of a source or the watermark.
            '-color_range', 'tv',
            '-g', '60',
            '-keyint_min', '30',
            '-movflags', '+faststart',
            '-color_primaries', '1',
            '-color_trc', '1',
            '-colorspace', '1',
        ]);
    }
}

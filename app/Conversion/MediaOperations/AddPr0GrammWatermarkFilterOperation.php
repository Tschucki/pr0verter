<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Models\Conversion;
use ProtoneMedia\LaravelFFMpeg\Filters\WatermarkFactory;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;

class AddPr0GrammWatermarkFilterOperation implements MediaFilterOperation
{
    public Conversion $conversion;

    public function __construct(Conversion $conversion)
    {
        $this->conversion = $conversion;
    }

    public function applyToMedia(MediaOpener $media): MediaOpener
    {
        if (! empty($this->conversion->segments)) {
            return $media;
        }

        return $media->addWatermark(function (WatermarkFactory $watermark) {
            $watermark->fromDisk('watermarks')
                ->open('pr0gramm-logo.png')
                ->right((int) (($this->conversion->metadata['width'] ?? 0) * 0.05))
                ->bottom((int) (($this->conversion->metadata['height'] ?? 0) * 0.05));
        });
    }
}

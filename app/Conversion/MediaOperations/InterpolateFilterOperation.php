<?php

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Models\Conversion;
use FFMpeg\Filters\Video\VideoFilters;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;

class InterpolateFilterOperation implements MediaFilterOperation
{
    public const EXPRESSION = 'minterpolate=fps=60';

    public Conversion $conversion;

    public function __construct(Conversion $conversion)
    {
        $this->conversion = $conversion;
    }

    public function applyToMedia(MediaOpener $media): MediaOpener
    {
        // MultiSegmentTrimOperation does it in its filter graph.
        if (! empty($this->conversion->segments)) {
            return $media;
        }

        $media->addFilter(function (VideoFilters $filters) {
            $filters->custom(self::EXPRESSION);
        });

        return $media;
    }
}

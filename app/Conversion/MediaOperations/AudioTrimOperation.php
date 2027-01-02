<?php

declare(strict_types=1);

namespace App\Conversion\MediaOperations;

use App\Contracts\MediaFilterOperation;
use App\Conversion\PlaybackSpeed;
use App\Models\Conversion;
use ProtoneMedia\LaravelFFMpeg\MediaOpener;

/**
 * Trims an audio-only export. Plain arguments instead of TrimFilterOperation's
 * ClipFilter, which only accepts video formats.
 */
final class AudioTrimOperation implements MediaFilterOperation
{
    public function __construct(private readonly Conversion $conversion) {}

    public function applyToMedia(MediaOpener $media): MediaOpener
    {
        $arguments = ['-ss', PlaybackSpeed::format((float) ($this->conversion->trim_start ?? 0))];

        if ($this->conversion->trim_end) {
            $arguments[] = '-t';
            $arguments[] = PlaybackSpeed::format(
                (float) $this->conversion->trim_end - (float) ($this->conversion->trim_start ?? 0)
            );
        }

        return $media->addFilter($arguments);
    }
}

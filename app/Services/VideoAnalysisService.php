<?php

declare(strict_types=1);

namespace App\Services;

use App\Enums\AudioCodec;
use App\Enums\VideoCodec;
use App\ValueObjects\VideoMetadata;
use FFMpeg\FFProbe;
use FFMpeg\FFProbe\DataMapping\Stream;
use FFMpeg\FFProbe\DataMapping\StreamCollection;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class VideoAnalysisService
{
    private const DURATION_TIMEOUT_SECONDS = 120;

    public function __construct(
        private readonly FFProbe $probe,
        private readonly MediaGuard $mediaGuard,
    ) {}

    public function analyze(string $filePath): VideoMetadata
    {
        $format = $this->probe->format($filePath);
        $streams = $this->probe->streams($filePath);

        $videoStream = $this->firstVideoStream($streams);
        $audioStream = $streams->audios()->first();

        $width = $videoStream?->get('width') ?? 0;
        $height = $videoStream?->get('height') ?? 0;
        $duration = (float) ($format->get('duration') ?? 0);
        // FFmpeg can jump only in files with an index and a known length. In
        // MPEG-TS it lands behind the last key frame and loses the picture.
        $isSeekable = $duration > 0 && preg_match('/\b(mov|matroska)\b/', (string) $format->get('format_name')) === 1;

        if ($duration <= 0) {
            $duration = $this->measureDuration($filePath);
        }

        $framerate = $this->extractFramerate($videoStream);
        $rotation = $this->extractRotation($videoStream);

        // FFmpeg turns the picture upright before any filter sees it.
        if ($rotation === 0 && $this->isShownSideways($videoStream)) {
            [$width, $height] = [$height, $width];
        }

        $videoCodecName = $videoStream?->get('codec_name');
        $audioCodecName = $audioStream?->get('codec_name');
        $audioSampleRate = $audioStream?->get('sample_rate');

        $videoCodec = $this->mapVideoCodec($videoCodecName);
        $audioCodec = $this->mapAudioCodec($audioCodecName);

        Log::info('Video analysis completed', [
            'width' => $width,
            'height' => $height,
            'duration' => $duration,
            'videoCodec' => $videoCodec?->value,
            'audioCodec' => $audioCodec?->value,
            'framerate' => $framerate,
            'rotation' => $rotation,
            'audioSampleRate' => $audioSampleRate,
        ]);

        return new VideoMetadata(
            width: $width,
            height: $height,
            duration: $duration,
            videoCodec: $videoCodec,
            audioCodec: $audioCodec,
            framerate: $framerate,
            rotation: $rotation,
            audioSampleRate: $audioSampleRate ? (int) $audioSampleRate : null,
            pixelFormat: $videoStream?->get('pix_fmt'),
            hasAudio: $audioStream !== null,
            hasDisplayRotation: $rotation !== 0 || $this->displayRotation($videoStream) !== 0,
            isSeekable: $isSeekable,
        );
    }

    /**
     * Skips cover images, which MP3 and M4A files store as a video stream.
     */
    private function firstVideoStream(StreamCollection $streams): ?Stream
    {
        foreach ($streams->videos() as $stream) {
            if ((int) ($stream->get('disposition', [])['attached_pic'] ?? 0) !== 1) {
                return $stream;
            }
        }

        return null;
    }

    /**
     * Browser recordings (WebM) are written without a length. Without it a
     * trim or a size limit would have nothing to calculate with.
     */
    private function measureDuration(string $filePath): float
    {
        $process = new Process([
            (string) config('laravel-ffmpeg.ffmpeg.binaries'),
            '-nostdin', '-v', 'error',
            ...$this->mediaGuard->inputOptions(),
            '-i', $filePath,
            '-map', '0:V:0?', '-map', '0:a:0?',
            '-c', 'copy', '-f', 'null', '-progress', '/dev/stdout', '-',
        ]);
        $process->setTimeout(self::DURATION_TIMEOUT_SECONDS);

        try {
            $process->run();
        } catch (ProcessTimedOutException) {
            return 0.0;
        }

        preg_match_all('/^out_time_us=(\d+)$/m', $process->getOutput(), $matches);

        return (int) (end($matches[1]) ?: 0) / 1_000_000;
    }

    private function displayRotation(?Stream $videoStream): int
    {
        foreach ((array) $videoStream?->get('side_data_list', []) as $sideData) {
            if ((int) ($sideData['rotation'] ?? 0) !== 0) {
                return (int) $sideData['rotation'];
            }
        }

        return 0;
    }

    private function isShownSideways(?Stream $videoStream): bool
    {
        return abs($this->displayRotation($videoStream)) % 180 === 90;
    }

    private function extractFramerate($videoStream): float
    {
        if ($videoStream === null) {
            return 30.0;
        }

        $rFrameRate = $videoStream->get('r_frame_rate');
        if ($rFrameRate && str_contains($rFrameRate, '/')) {
            [$num, $den] = explode('/', $rFrameRate);
            if ($den > 0) {
                return (float) ($num / $den);
            }
        }

        $avgFrameRate = $videoStream->get('avg_frame_rate');
        if ($avgFrameRate && str_contains($avgFrameRate, '/')) {
            [$num, $den] = explode('/', $avgFrameRate);
            if ($den > 0) {
                return (float) ($num / $den);
            }
        }

        return 30.0;
    }

    private function extractRotation($videoStream): int
    {
        if ($videoStream === null) {
            return 0;
        }

        $rotation = $videoStream->get('rotation');
        if ($rotation !== null) {
            return abs((int) $rotation);
        }

        $tags = $videoStream->get('tags');
        if (is_array($tags) && isset($tags['rotate'])) {
            return abs((int) $tags['rotate']);
        }

        return 0;
    }

    private function mapVideoCodec(?string $codecName): ?VideoCodec
    {
        if ($codecName === null) {
            return null;
        }

        return match ($codecName) {
            'h264' => VideoCodec::H264,
            'vp9' => VideoCodec::VP9,
            'vp8' => VideoCodec::VP8,
            'hevc', 'h265' => VideoCodec::HEVC,
            'av1' => VideoCodec::AV1,
            default => null,
        };
    }

    private function mapAudioCodec(?string $codecName): ?AudioCodec
    {
        if ($codecName === null) {
            return null;
        }

        return match ($codecName) {
            'aac' => AudioCodec::AAC,
            'opus' => AudioCodec::OPUS,
            'vorbis' => AudioCodec::VORBIS,
            'mp3' => AudioCodec::MP3,
            default => null,
        };
    }
}

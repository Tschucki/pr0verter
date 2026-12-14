<?php

namespace App\Events;

use App\Events\Concerns\DispatchesLive;
use App\Models\Conversion;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class DownloadProgress implements ShouldBroadcastNow
{
    use DispatchesLive;
    use InteractsWithSockets;
    use SerializesModels;

    public ?string $conversionId;

    public ?string $sessionId;

    public ?string $progressTarget;

    public ?string $percentage;

    public ?string $size;

    public ?string $speed;

    /**
     * Download speed in megabytes (10^6 bytes) per second, null while yt-dlp reports it as unknown.
     */
    public ?float $speedInMegabytes;

    public ?string $eta;

    /**
     * Which media file is being downloaded: video and audio come as separate
     * files from YouTube and others, each going from 0 to 100 %.
     */
    public ?int $part = null;

    /**
     * reading_page, downloading, merging, extracting_audio or post_processing.
     */
    public ?string $stage = null;

    private ?string $totalTime;

    public function __construct(string $conversionId, ?string $progressTarget = null, ?string $percentage = null, ?string $size = null, ?string $speed = null, ?string $eta = null, ?string $totalTime = null, ?int $part = null, ?string $stage = 'downloading')
    {
        $this->conversionId = $conversionId;
        // Null when the conversion was deleted while the download was still running.
        $this->sessionId = Conversion::whereKey($conversionId)->value('session_id');
        $this->progressTarget = $progressTarget;
        $this->percentage = $percentage;
        $this->size = $size;
        $this->speed = $speed;
        $this->speedInMegabytes = self::toMegabytesPerSecond($speed);
        $this->eta = $eta;
        $this->totalTime = $totalTime;
        $this->part = $part;
        $this->stage = $stage;
    }

    public function broadcastWhen(): bool
    {
        return $this->sessionId !== null;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('session.' . $this->sessionId),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        return [
            'conversionId' => $this->conversionId,
            'percentage' => $this->percentage,
            'size' => $this->size,
            'speed' => $this->speed,
            'speedInMegabytes' => $this->speedInMegabytes,
            'eta' => $this->eta,
            'part' => $this->part,
            'stage' => $this->stage,
        ];
    }

    private static function toMegabytesPerSecond(?string $speed): ?float
    {
        if ($speed === null || preg_match('/^(?<value>\d+(?:\.\d+)?)(?<unit>K|M|G|T)?(?<binary>i)?B\/s$/i', trim($speed), $match) !== 1) {
            return null;
        }

        $base = ($match['binary'] ?? '') !== '' ? 1024 : 1000;
        $exponent = match (strtoupper($match['unit'] ?? '')) {
            'K' => 1,
            'M' => 2,
            'G' => 3,
            'T' => 4,
            default => 0,
        };

        return round((float) $match['value'] * $base ** $exponent / 1_000_000, 2);
    }
}

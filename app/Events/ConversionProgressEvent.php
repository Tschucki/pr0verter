<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Concerns\DispatchesLive;
use App\Models\Conversion;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Encoding progress, sent straight from the worker: a queued event arrives late
 * and can overtake the status change it belongs to.
 */
class ConversionProgressEvent implements ShouldBroadcastNow
{
    use DispatchesLive;
    use InteractsWithSockets;
    use SerializesModels;

    public ?string $sessionId;

    public string $conversionId;

    /**
     * Over all passes, 0–100.
     */
    public int $percentage;

    /**
     * Estimated seconds until the encoding is done, null until it can be told.
     */
    public ?int $remaining;

    /**
     * Encoding speed as FFmpeg reports it (kbit/s).
     */
    public ?float $rate;

    public function __construct(
        string $conversionId,
        int|float|string $percentage,
        int|float|string|null $remaining = null,
        int|float|string|null $rate = null,
    ) {
        $this->conversionId = $conversionId;
        $this->percentage = max(0, min(100, (int) $percentage));
        $this->remaining = $remaining !== null ? max(0, (int) $remaining) : null;
        $this->rate = $rate !== null ? (float) $rate : null;
        // Null when the conversion was deleted while the encoding was still running.
        $this->sessionId = Conversion::whereKey($conversionId)->value('session_id');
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
     * @return array{conversionId: string, percentage: int, remaining: ?int, rate: ?float}
     */
    public function broadcastWith(): array
    {
        return [
            'conversionId' => $this->conversionId,
            'percentage' => $this->percentage,
            'remaining' => $this->remaining,
            'rate' => $this->rate,
        ];
    }
}

<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Concerns\DispatchesLive;
use Illuminate\Broadcasting\Channel;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

class ConversionFinished implements ShouldBroadcastNow
{
    use DispatchesLive;
    use InteractsWithSockets;
    use SerializesModels;

    public string $sessionId;

    // Declared with a default: events queued before this property existed
    // are unserialized without it.
    public ?string $conversionId = null;

    public function __construct(string $sessionId, ?string $conversionId = null)
    {
        $this->sessionId = $sessionId;
        $this->conversionId = $conversionId;
    }

    public function broadcastOn(): array
    {
        return [
            new Channel('session.' . $this->sessionId),
        ];
    }
}

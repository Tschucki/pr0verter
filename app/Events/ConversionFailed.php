<?php

declare(strict_types=1);

namespace App\Events;

use App\Events\Concerns\BroadcastsToSession;
use App\Events\Concerns\DispatchesLive;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Queue\SerializesModels;

/**
 * Carries only the message meant for the user, never error_details.
 */
class ConversionFailed implements ShouldBroadcastNow
{
    use BroadcastsToSession;
    use DispatchesLive;
    use InteractsWithSockets;
    use SerializesModels;

    public function __construct(
        public string $sessionId,
        public string $conversionId,
        public ?string $message = null,
    ) {}

}

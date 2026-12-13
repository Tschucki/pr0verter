<?php

namespace App\Events;

use App\Events\Concerns\BroadcastsToSession;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class PreviousFilesDeleted implements ShouldBroadcast, ShouldQueue
{
    use BroadcastsToSession;
    use Dispatchable;
    use InteractsWithSockets;
    use SerializesModels;

    public string $queue = 'events';

    public function __construct(public string $sessionId)
    {
        //
    }

}

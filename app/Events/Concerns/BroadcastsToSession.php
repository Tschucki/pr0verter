<?php

declare(strict_types=1);

namespace App\Events\Concerns;

use App\Support\SessionChannel;
use Illuminate\Broadcasting\Channel;
use ReflectionClass;
use ReflectionProperty;

/**
 * Broadcasts an event on the channel of its session, without the session ID
 * in the payload. The event keeps its session ID in a public $sessionId.
 */
trait BroadcastsToSession
{
    /**
     * @return array<int, Channel>
     */
    public function broadcastOn(): array
    {
        return [
            new Channel(SessionChannel::name((string) $this->sessionId)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function broadcastWith(): array
    {
        $payload = [];

        foreach ((new ReflectionClass($this))->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || in_array($property->getName(), ['sessionId', 'queue', 'socket'], true)) {
                continue;
            }

            $payload[$property->getName()] = $property->getValue($this);
        }

        return $payload;
    }
}

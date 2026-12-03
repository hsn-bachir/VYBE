<?php

namespace App\Events;

use Illuminate\Broadcasting\PresenceChannel;

abstract class DiscussionBroadcastEvent
{
    /** @param array<string, mixed> $payload */
    public function __construct(
        public readonly int $roomId,
        protected readonly array $payload,
    ) {}

    /** @return list<PresenceChannel> */
    public function broadcastOn(): array
    {
        return [new PresenceChannel("discussion.room.{$this->roomId}")];
    }

    /** @return array<string, mixed> */
    public function broadcastWith(): array
    {
        return $this->payload;
    }

    abstract public function broadcastAs(): string;
}

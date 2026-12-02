<?php

namespace App\Events;

class DiscussionRoomUpdated extends DiscussionBroadcastEvent
{
    public function broadcastAs(): string
    {
        return 'discussion.room.updated';
    }
}

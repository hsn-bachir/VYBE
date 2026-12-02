<?php

namespace App\Events;

class DiscussionMessageCreated extends DiscussionBroadcastEvent
{
    public function broadcastAs(): string
    {
        return 'discussion.message.created';
    }
}

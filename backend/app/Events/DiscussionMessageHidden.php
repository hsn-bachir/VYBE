<?php

namespace App\Events;

class DiscussionMessageHidden extends DiscussionBroadcastEvent
{
    public function broadcastAs(): string
    {
        return 'discussion.message.hidden';
    }
}

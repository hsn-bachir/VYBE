<?php

namespace App\Services;

use App\Models\DiscussionRealtimeRevocation;

class DiscussionRealtimeRevocationGuard
{
    public function mayBroadcastToRoom(int $roomId): bool
    {
        return ! DiscussionRealtimeRevocation::query()
            ->where(function ($query) use ($roomId): void {
                $query->whereNull('discussion_room_id')
                    ->orWhere('discussion_room_id', $roomId);
            })
            ->exists();
    }
}

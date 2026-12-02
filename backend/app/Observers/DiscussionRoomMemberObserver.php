<?php

namespace App\Observers;

use App\Models\DiscussionRoomMember;
use App\Services\DiscussionRealtimeRevoker;

class DiscussionRoomMemberObserver
{
    public function __construct(private DiscussionRealtimeRevoker $revoker) {}

    public function updated(DiscussionRoomMember $member): void
    {
        $becameBanned = $member->wasChanged('status')
            && $member->status === DiscussionRoomMember::STATUS_BANNED;
        $leftRoom = $member->wasChanged('left_at') && $member->left_at !== null;

        if ($becameBanned || $leftRoom) {
            $this->revoker->room((int) $member->user_id, (int) $member->discussion_room_id);
        }
    }

    public function deleted(DiscussionRoomMember $member): void
    {
        $this->revoker->room((int) $member->user_id, (int) $member->discussion_room_id);
    }
}

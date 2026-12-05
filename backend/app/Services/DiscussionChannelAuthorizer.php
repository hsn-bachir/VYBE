<?php

namespace App\Services;

use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Models\User;

class DiscussionChannelAuthorizer
{
    public function __construct(private DiscussionRealtime $realtime) {}

    /** @return array{id: int, username: string, avatar_url: ?string}|false */
    public function authorize(User $actor, int $roomId): array|false
    {
        if (! $this->realtime->configured() || $roomId < 1) {
            return false;
        }

        $user = User::query()->find($actor->getKey());
        if (! $user || ! $user->hasVerifiedEmail() || ! $user->canAccessAccount()) {
            return false;
        }

        if (! DiscussionRoom::query()->whereKey($roomId)->exists()) {
            return false;
        }

        $membership = DiscussionRoomMember::query()
            ->where('discussion_room_id', $roomId)
            ->where('user_id', $user->id)
            ->whereNull('left_at')
            ->first();

        if ($membership?->status === DiscussionRoomMember::STATUS_BANNED) {
            return false;
        }

        $activeModerator = $user->canWriteCommunity() && $user->canModerate();
        if (! $membership && ! $activeModerator) {
            return false;
        }

        return [
            'id' => (int) $user->id,
            'username' => $user->username,
            'avatar_url' => $user->avatar_url,
        ];
    }
}

<?php

namespace App\Services;

use App\Models\AdministrativeAction;
use App\Models\DiscussionMessage;
use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class DiscussionModerationService
{
    public function __construct(private DiscussionBroadcasts $broadcasts) {}

    public function message(User $actor, int $messageId, string $visibility, ?string $reason): DiscussionMessage
    {
        return DB::transaction(function () use ($actor, $messageId, $visibility, $reason): DiscussionMessage {
            $current = $this->actor($actor);
            $message = DiscussionMessage::query()->whereKey($messageId)->lockForUpdate()->firstOrFail();
            if ($message->visibility === $visibility) {
                return $message->load('author:id,username,avatar_url');
            }
            $before = $message->visibility;
            $message->fill([
                'visibility' => $visibility,
                'hidden_at' => $visibility === DiscussionMessage::VISIBILITY_HIDDEN ? now() : null,
                'hidden_by' => $visibility === DiscussionMessage::VISIBILITY_HIDDEN ? $current->id : null,
                'moderation_reason' => $visibility === DiscussionMessage::VISIBILITY_HIDDEN ? $reason : null,
            ])->save();
            $this->audit($current, $visibility === DiscussionMessage::VISIBILITY_HIDDEN
                ? 'discussion.message_hidden' : 'discussion.message_restored', 'discussion_message', $message->id, $reason, [
                    'room_id' => $message->discussion_room_id, 'from' => $before, 'to' => $visibility,
                ]);
            // The same body-free event carries hidden_at=null on restoration;
            // clients then refetch authoritative history instead of receiving a hidden body.
            $this->broadcasts->messageHidden($message);

            return $message->load('author:id,username,avatar_url');
        }, 3);
    }

    public function member(User $actor, int $roomId, int $userId, string $status, ?string $reason): DiscussionRoomMember
    {
        return DB::transaction(function () use ($actor, $roomId, $userId, $status, $reason): DiscussionRoomMember {
            $current = $this->actor($actor);
            if ($current->id === $userId && $status !== DiscussionRoomMember::STATUS_ACTIVE) {
                $this->conflict('Moderators cannot restrict their own room membership.', 'SELF_MODERATION_NOT_ALLOWED');
            }
            DiscussionRoom::query()->whereKey($roomId)->lockForUpdate()->firstOrFail();
            $membership = DiscussionRoomMember::query()->where('discussion_room_id', $roomId)
                ->where('user_id', $userId)->lockForUpdate()->firstOrFail();
            if ($membership->status === $status) {
                return $membership->load('user:id,username');
            }
            $before = $membership->status;
            $membership->fill([
                'status' => $status,
                'left_at' => $status === DiscussionRoomMember::STATUS_ACTIVE ? null : $membership->left_at,
                'moderated_at' => now(),
                'moderated_by' => $current->id,
                'moderation_reason' => $status === DiscussionRoomMember::STATUS_ACTIVE ? null : $reason,
            ])->save();
            $action = match ($status) {
                DiscussionRoomMember::STATUS_MUTED => 'discussion.member_muted',
                DiscussionRoomMember::STATUS_BANNED => 'discussion.member_banned',
                default => 'discussion.member_restored',
            };
            $this->audit($current, $action, 'discussion_member', $membership->id, $reason, [
                'room_id' => $roomId, 'user_id' => $userId, 'from' => $before, 'to' => $status,
            ]);

            return $membership->load('user:id,username');
        }, 3);
    }

    public function room(User $actor, int $roomId, string $status, ?string $reason): DiscussionRoom
    {
        return DB::transaction(function () use ($actor, $roomId, $status, $reason): DiscussionRoom {
            $current = $this->actor($actor);
            $room = DiscussionRoom::query()->whereKey($roomId)->lockForUpdate()->firstOrFail();
            if ($room->status === $status) {
                return $room;
            }
            $before = $room->status;
            $room->fill([
                'status' => $status,
                'closed_at' => $status === DiscussionRoom::STATUS_CLOSED ? now() : null,
                'closed_by' => $status === DiscussionRoom::STATUS_CLOSED ? $current->id : null,
            ])->save();
            $this->audit($current, $status === DiscussionRoom::STATUS_CLOSED
                ? 'discussion.room_closed' : 'discussion.room_reopened', 'discussion_room', $room->id, $reason, [
                    'from' => $before, 'to' => $status,
                ]);
            $this->broadcasts->roomUpdated($room);

            return $room;
        }, 3);
    }

    private function actor(User $actor): User
    {
        $current = AccountAccess::lock($actor, true);
        if (! $current->canModerate()) {
            throw new HttpResponseException(response()->json([
                'message' => 'You do not have permission to access this resource.', 'code' => 'FORBIDDEN',
            ], 403)->header('Cache-Control', 'no-store, private'));
        }

        return $current;
    }

    private function audit(User $actor, string $action, string $type, int $id, ?string $reason, array $details): void
    {
        AdministrativeAction::query()->create([
            'actor_id' => $actor->id, 'action' => $action, 'target_type' => $type,
            'target_id' => $id, 'reason' => $reason, 'details' => $details, 'created_at' => now(),
        ]);
    }

    private function conflict(string $message, string $code): never
    {
        throw new HttpResponseException(response()->json(compact('message', 'code'), 409)
            ->header('Cache-Control', 'no-store, private'));
    }
}

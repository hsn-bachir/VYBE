<?php

namespace App\Services;

use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Models\DiscussionMessage;
use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class DiscussionRoomService
{
    public function __construct(
        private MovieCatalogClient $catalog,
        private DiscussionBroadcasts $broadcasts,
    ) {}

    /** @return array{0: DiscussionRoom, 1: DiscussionRoomMember, 2: bool} */
    public function join(User $actor, int $tmdbId): array
    {
        if (! $actor->canWriteCommunity()) {
            return $this->existingRestrictedMembership($actor, $tmdbId);
        }

        $room = DiscussionRoom::query()->where('tmdb_id', $tmdbId)->first();
        if (! $room) {
            $this->catalog->details($tmdbId);
        }

        try {
            return $this->joinTransaction($actor, $tmdbId);
        } catch (UniqueConstraintViolationException) {
            // The unique room/movie or room/user constraint settles concurrent first joins.
            return $this->joinTransaction($actor, $tmdbId);
        }
    }

    /** @return array{0: DiscussionRoom, 1: DiscussionRoomMember, 2: false} */
    private function existingRestrictedMembership(User $actor, int $tmdbId): array
    {
        $room = DiscussionRoom::query()->where('tmdb_id', $tmdbId)->first();
        $membership = $room ? DiscussionRoomMember::query()
            ->where('discussion_room_id', $room->id)
            ->where('user_id', $actor->id)
            ->whereNull('left_at')
            ->first() : null;

        if (! $room || ! $membership || $membership->status === DiscussionRoomMember::STATUS_BANNED) {
            $this->forbidden('This account cannot join this discussion room.', 'ACCOUNT_RESTRICTED');
        }

        return [$room, $membership, false];
    }

    /** @return array{0: DiscussionRoom, 1: ?DiscussionRoomMember} */
    public function room(User $actor, int $roomId): array
    {
        return $this->access($actor, $roomId);
    }

    /** @return array{messages: list<DiscussionMessage>, meta: array<string, int|bool|null>} */
    public function history(User $actor, int $roomId, ?int $beforeId, ?int $afterId, int $limit, array $ids = []): array
    {
        [$room] = $this->access($actor, $roomId);
        $moderator = $actor->canWriteCommunity() && $actor->canModerate();
        $query = DiscussionMessage::query()->where('discussion_room_id', $room->id)
            ->with('author:id,username,avatar_url');
        if (! $moderator) {
            $query->where('visibility', DiscussionMessage::VISIBILITY_VISIBLE);
        }
        if ($ids !== []) {
            $rows = $query->whereIn('id', $ids)->orderBy('id')->get();

            return ['messages' => $rows->all(), 'meta' => ['has_more' => false, 'next_before_id' => null, 'latest_id' => null]];
        }

        if ($afterId !== null) {
            $rows = $query->where('id', '>', $afterId)->orderBy('id')->limit($limit + 1)->get();
        } else {
            if ($beforeId !== null) {
                $query->where('id', '<', $beforeId);
            }
            $rows = $query->orderByDesc('id')->limit($limit + 1)->get();
        }

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        if ($afterId === null) {
            $rows = $rows->reverse()->values();
        } else {
            $rows = $rows->values();
        }

        return ['messages' => $rows->all(), 'meta' => [
            'has_more' => $hasMore,
            'next_before_id' => $rows->isEmpty() ? null : (int) $rows->first()->id,
            'latest_id' => $rows->isEmpty() ? $afterId : (int) $rows->last()->id,
        ]];
    }

    /** @return array{0: DiscussionMessage, 1: bool} */
    public function send(User $actor, int $roomId, string $body, string $nonce): array
    {
        try {
            return DB::transaction(function () use ($actor, $roomId, $body, $nonce): array {
                $current = AccountAccess::lock($actor, true);
                $room = DiscussionRoom::query()->whereKey($roomId)->lockForUpdate()->first();
                if (! $room) {
                    $this->notFound();
                }
                $membership = DiscussionRoomMember::query()->where('discussion_room_id', $room->id)
                    ->where('user_id', $current->id)->lockForUpdate()->first();
                $this->assertCanSend($membership, $room);
                DiscussionTiming::mark($nonce, 'room_authorized');

                $existing = DiscussionMessage::query()->where('discussion_room_id', $room->id)
                    ->where('user_id', $current->id)->where('client_nonce', $nonce)->first();
                if ($existing) {
                    return [$this->replay($existing, $body), true];
                }

                DiscussionTiming::mark($nonce, 'persistence_started');
                $message = DiscussionMessage::query()->create([
                    'discussion_room_id' => $room->id,
                    'user_id' => $current->id,
                    'body' => $body,
                    'client_nonce' => $nonce,
                    'visibility' => DiscussionMessage::VISIBILITY_VISIBLE,
                ]);
                DiscussionTiming::mark($nonce, 'insert_finished');

                $message->setRelation('author', $current);
                $this->broadcasts->messageCreated($message);

                return [$message, false];
            }, 3);
        } catch (UniqueConstraintViolationException) {
            $message = DiscussionMessage::query()->where('discussion_room_id', $roomId)
                ->where('user_id', $actor->id)->where('client_nonce', $nonce)
                ->with('author:id,username,avatar_url')->first();
            if ($message) {
                return [$this->replay($message, $body), true];
            }
            throw new \RuntimeException('Unable to confirm message submission.');
        }
    }

    public function leave(User $actor, int $roomId): void
    {
        DB::transaction(function () use ($actor, $roomId): void {
            $current = AccountAccess::lock($actor);
            $room = DiscussionRoom::query()->whereKey($roomId)->first();
            if (! $room) {
                $this->notFound();
            }
            $membership = DiscussionRoomMember::query()->where('discussion_room_id', $room->id)
                ->where('user_id', $current->id)->lockForUpdate()->first();
            if (! $membership) {
                $this->notFound();
            }
            if ($membership->status === DiscussionRoomMember::STATUS_BANNED) {
                $this->forbidden('This account is banned from this discussion room.', 'ROOM_MEMBERSHIP_BANNED');
            }
            if ($membership->left_at === null) {
                $membership->left_at = now();
                $membership->save();
            }
        }, 3);
    }

    /** @return array{0: DiscussionRoom, 1: DiscussionRoomMember, 2: bool} */
    private function joinTransaction(User $actor, int $tmdbId): array
    {
        return DB::transaction(function () use ($actor, $tmdbId): array {
            $current = AccountAccess::lock($actor, true);
            $room = DiscussionRoom::query()->where('tmdb_id', $tmdbId)->lockForUpdate()->first();
            $created = false;
            if (! $room) {
                $room = DiscussionRoom::query()->create([
                    'tmdb_id' => $tmdbId,
                    'created_by' => $current->id,
                    'status' => DiscussionRoom::STATUS_OPEN,
                ]);
                $created = true;
            }
            if ($room->status === DiscussionRoom::STATUS_CLOSED) {
                $this->conflict('This discussion room is closed.', 'ROOM_CLOSED');
            }

            $membership = DiscussionRoomMember::query()->where('discussion_room_id', $room->id)
                ->where('user_id', $current->id)->lockForUpdate()->first();
            if ($membership?->status === DiscussionRoomMember::STATUS_BANNED) {
                $this->forbidden('This account is banned from this discussion room.', 'ROOM_MEMBERSHIP_BANNED');
            }
            if (! $membership) {
                $membership = DiscussionRoomMember::query()->create([
                    'discussion_room_id' => $room->id,
                    'user_id' => $current->id,
                    'status' => DiscussionRoomMember::STATUS_ACTIVE,
                    'joined_at' => now(),
                ]);
            } elseif ($membership->left_at !== null) {
                $membership->joined_at = now();
                $membership->left_at = null;
                $membership->save();
            }

            return [$room, $membership, $created];
        }, 3);
    }

    /** @return array{0: DiscussionRoom, 1: ?DiscussionRoomMember} */
    private function access(User $actor, int $roomId): array
    {
        $room = DiscussionRoom::query()->find($roomId);
        if (! $room) {
            $this->notFound();
        }
        $membership = DiscussionRoomMember::query()->where('discussion_room_id', $room->id)
            ->where('user_id', $actor->id)->whereNull('left_at')->first();
        if ($membership?->status === DiscussionRoomMember::STATUS_BANNED) {
            $this->forbidden('This account is banned from this discussion room.', 'ROOM_MEMBERSHIP_BANNED');
        }
        if (! $membership && ! ($actor->canWriteCommunity() && $actor->canModerate())) {
            $this->notFound();
        }

        return [$room, $membership];
    }

    private function assertCanSend(?DiscussionRoomMember $membership, DiscussionRoom $room): void
    {
        if (! $membership || $membership->left_at !== null) {
            $this->notFound();
        }
        if ($membership->status === DiscussionRoomMember::STATUS_BANNED) {
            $this->forbidden('This account is banned from this discussion room.', 'ROOM_MEMBERSHIP_BANNED');
        }
        if ($membership->status === DiscussionRoomMember::STATUS_MUTED) {
            $this->forbidden('This account is muted in this discussion room.', 'ROOM_MEMBERSHIP_MUTED');
        }
        if ($room->status === DiscussionRoom::STATUS_CLOSED) {
            $this->conflict('This discussion room is closed.', 'ROOM_CLOSED');
        }
    }

    private function replay(DiscussionMessage $message, string $body): DiscussionMessage
    {
        if (! hash_equals($message->body, $body)) {
            $this->conflict('This message identifier was already used for different content.', 'MESSAGE_NONCE_CONFLICT');
        }

        return $message->loadMissing('author:id,username,avatar_url');
    }

    private function forbidden(string $message, string $code): never
    {
        throw new HttpResponseException(response()->json(compact('message', 'code'), 403)
            ->header('Cache-Control', 'no-store, private'));
    }

    private function conflict(string $message, string $code): never
    {
        throw new HttpResponseException(response()->json(compact('message', 'code'), 409)
            ->header('Cache-Control', 'no-store, private'));
    }

    private function notFound(): never
    {
        throw new HttpResponseException(response()->json([
            'message' => 'Discussion room not found.', 'code' => 'DISCUSSION_ROOM_NOT_FOUND',
        ], 404)->header('Cache-Control', 'no-store, private'));
    }
}

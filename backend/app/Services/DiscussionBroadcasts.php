<?php

namespace App\Services;

use App\Events\DiscussionBroadcastEvent;
use App\Events\DiscussionMessageCreated;
use App\Events\DiscussionMessageHidden;
use App\Events\DiscussionRoomUpdated;
use App\Jobs\DeliverDiscussionBroadcast;
use App\Models\DiscussionMessage;
use App\Models\DiscussionRoom;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiscussionBroadcasts
{
    public function __construct(
        private DiscussionRealtime $realtime,
    ) {}

    public function messageCreated(DiscussionMessage $message): void
    {
        if ($message->visibility !== DiscussionMessage::VISIBILITY_VISIBLE) {
            return;
        }

        $message->loadMissing('author:id,username,avatar_url');
        $this->dispatch(new DiscussionMessageCreated((int) $message->discussion_room_id, [
            'id' => (int) $message->id,
            'room_id' => (int) $message->discussion_room_id,
            'visibility' => DiscussionMessage::VISIBILITY_VISIBLE,
            'body' => $message->body,
            'client_nonce' => $message->client_nonce,
            'author' => $message->author ? [
                'id' => (int) $message->author->id,
                'username' => $message->author->username,
                'avatar_url' => $message->author->avatar_url,
            ] : null,
            'created_at' => $message->created_at?->toISOString(),
        ]));
    }

    public function messageHidden(DiscussionMessage $message): void
    {
        $this->dispatch(new DiscussionMessageHidden((int) $message->discussion_room_id, [
            'room_id' => (int) $message->discussion_room_id,
            'message_id' => (int) $message->id,
            'hidden_at' => $message->hidden_at?->toISOString(),
        ]));
    }

    public function roomUpdated(DiscussionRoom $room): void
    {
        $this->dispatch(new DiscussionRoomUpdated((int) $room->id, [
            'room_id' => (int) $room->id,
            'status' => $room->status,
            'updated_at' => $room->updated_at?->toISOString(),
        ]));
    }

    private function dispatch(DiscussionBroadcastEvent $event): void
    {
        if (! $this->realtime->configured()) {
            return;
        }

        DB::afterCommit(function () use ($event): void {
            $nonce = $event instanceof DiscussionMessageCreated ? ($event->broadcastWith()['client_nonce'] ?? null) : null;
            DiscussionTiming::mark($nonce, 'committed');
            try {
                DiscussionTiming::mark($nonce, 'enqueue_started');
                DeliverDiscussionBroadcast::dispatch($event)
                    ->onConnection((string) config('discussions.realtime.queue_connection', 'database'))
                    ->onQueue((string) config('discussions.realtime.queue', 'broadcasts'))
                    ->afterCommit();
                DiscussionTiming::mark($nonce, 'enqueued');
            } catch (Throwable $exception) {
                DiscussionTiming::mark($nonce, 'enqueue_failed');
                // Persistence remains authoritative; log identifiers only, never message bodies.
                Log::warning('Discussion broadcast could not be queued.', [
                    'event' => $event::class,
                    'room_id' => $event->roomId,
                    'exception' => $exception::class,
                ]);
            }
        });
    }
}

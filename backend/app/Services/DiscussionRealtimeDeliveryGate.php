<?php

namespace App\Services;

use App\Models\DiscussionRoom;
use Closure;
use Illuminate\Support\Facades\DB;

class DiscussionRealtimeDeliveryGate
{
    public function __construct(private DiscussionRealtimeRevocationGuard $revocations) {}

    public function lockGlobal(): void
    {
        DB::table('discussion_realtime_delivery_locks')
            ->where('id', 1)
            ->lockForUpdate()
            ->firstOrFail();
    }

    public function lockRoom(int $roomId): bool
    {
        return DiscussionRoom::query()->whereKey($roomId)->lockForUpdate()->first(['id']) !== null;
    }

    public function deliver(int $roomId, Closure $delivery, ?string $nonce = null): bool
    {
        DiscussionTiming::mark($nonce, 'delivery_authorization_started');

        return DB::transaction(function () use ($roomId, $delivery, $nonce): bool {
            // This global gate serializes delivery with account-wide revocation.
            // The room lock separately serializes delivery with leave/room bans.
            $this->lockGlobal();
            DiscussionTiming::mark($nonce, 'global_lock_acquired');
            if (! $this->lockRoom($roomId)) {
                return false;
            }
            DiscussionTiming::mark($nonce, 'room_lock_acquired');
            if (! $this->revocations->mayBroadcastToRoom($roomId)) {
                return false;
            }

            // Keep both locks until the bounded Reverb request has completed.
            $delivery();

            return true;
        }, 3);
    }
}

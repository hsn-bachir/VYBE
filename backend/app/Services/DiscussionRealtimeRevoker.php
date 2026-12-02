<?php

namespace App\Services;

use App\Jobs\TerminateDiscussionRealtimeConnections;
use App\Models\DiscussionRealtimeRevocation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class DiscussionRealtimeRevoker
{
    public function __construct(
        private DiscussionRealtime $realtime,
        private DiscussionRealtimeDeliveryGate $deliveryGate,
    ) {}

    public function room(int $userId, int $roomId): void
    {
        $this->transaction(function () use ($userId, $roomId): void {
            $this->deliveryGate->lockRoom($roomId);
            $this->record("room:{$roomId}:user:{$userId}", $userId, $roomId);
        });
    }

    public function global(int $userId): void
    {
        $this->transaction(function () use ($userId): void {
            $this->deliveryGate->lockGlobal();
            $this->record("global:user:{$userId}", $userId, null);
        });
    }

    public function queue(DiscussionRealtimeRevocation $revocation): void
    {
        try {
            TerminateDiscussionRealtimeConnections::dispatch($revocation->id)
                ->onConnection((string) config('discussions.realtime.queue_connection', 'database'))
                ->onQueue((string) config('discussions.realtime.queue', 'broadcasts'));
        } catch (Throwable $exception) {
            // The durable fence remains. Operators can retry without risking disclosure.
            Log::warning('Discussion realtime revocation could not be queued.', [
                'revocation_id' => $revocation->id,
                'exception' => $exception::class,
            ]);
        }
    }

    private function record(string $scopeKey, int $userId, ?int $roomId): void
    {
        if (! $this->realtime->configured()) {
            return;
        }

        $inserted = DB::table('discussion_realtime_revocations')->insertOrIgnore([
            'scope_key' => $scopeKey,
            'user_id' => $userId,
            'discussion_room_id' => $roomId,
            'attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        if ($inserted === 0) {
            return;
        }

        $revocation = DiscussionRealtimeRevocation::query()->where('scope_key', $scopeKey)->firstOrFail();
        DB::afterCommit(fn () => $this->queue($revocation));
    }

    private function transaction(callable $operation): void
    {
        if (DB::transactionLevel() > 0) {
            $operation();

            return;
        }

        DB::transaction($operation, 3);
    }
}

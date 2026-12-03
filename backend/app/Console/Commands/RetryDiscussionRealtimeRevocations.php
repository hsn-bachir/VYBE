<?php

namespace App\Console\Commands;

use App\Models\DiscussionRealtimeRevocation;
use App\Services\DiscussionRealtimeRevoker;
use Illuminate\Console\Command;

class RetryDiscussionRealtimeRevocations extends Command
{
    protected $signature = 'discussion:retry-realtime-revocations {--limit=100 : Maximum pending fences to queue}';

    protected $description = 'Queue pending discussion WebSocket revocations without exposing user data';

    public function handle(DiscussionRealtimeRevoker $revoker): int
    {
        $limit = max(1, min(1000, (int) $this->option('limit')));
        $revocations = DiscussionRealtimeRevocation::query()->oldest('id')->limit($limit)->get();

        foreach ($revocations as $revocation) {
            $revoker->queue($revocation);
        }

        $this->info("Queued {$revocations->count()} pending discussion realtime revocation(s).");

        return self::SUCCESS;
    }
}

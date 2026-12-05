<?php

namespace App\Jobs;

use App\Events\DiscussionBroadcastEvent;
use App\Events\DiscussionMessageCreated;
use App\Services\DiscussionRealtimeDeliveryGate;
use App\Services\DiscussionTiming;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Broadcast;

class DeliverDiscussionBroadcast implements ShouldQueueAfterCommit
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public int $timeout = 10;

    /** @var list<int> */
    public array $backoff = [1, 5];

    public function __construct(public readonly DiscussionBroadcastEvent $event) {}

    public function handle(DiscussionRealtimeDeliveryGate $gate): void
    {
        $nonce = $this->event instanceof DiscussionMessageCreated ? ($this->event->broadcastWith()['client_nonce'] ?? null) : null;
        DiscussionTiming::mark($nonce, 'job_started');
        $gate->deliver($this->event->roomId, function () use ($nonce): void {
            DiscussionTiming::mark($nonce, 'reverb_started');
            Broadcast::connection('reverb')->broadcast(
                $this->event->broadcastOn(),
                $this->event->broadcastAs(),
                $this->event->broadcastWith(),
            );
            DiscussionTiming::mark($nonce, 'reverb_accepted');
        }, $nonce);
        DiscussionTiming::mark($nonce, 'job_completed');
    }
}

<?php

namespace App\Jobs;

use App\Events\DiscussionBroadcastEvent;
use App\Services\DiscussionRealtimeDeliveryGate;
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
        $gate->deliver($this->event->roomId, function (): void {
            Broadcast::connection('reverb')->broadcast(
                $this->event->broadcastOn(),
                $this->event->broadcastAs(),
                $this->event->broadcastWith(),
            );
        });
    }
}

<?php

namespace App\Jobs;

use App\Models\DiscussionRealtimeRevocation;
use Illuminate\Broadcasting\Broadcasters\PusherBroadcaster;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Broadcast;
use Throwable;

class TerminateDiscussionRealtimeConnections implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public int $timeout = 8;

    /** @var list<int> */
    public array $backoff = [1, 5, 15, 30];

    public function __construct(public readonly int $revocationId) {}

    public function handle(): void
    {
        $revocation = DiscussionRealtimeRevocation::query()->find($this->revocationId);
        if (! $revocation) {
            return;
        }

        try {
            $broadcaster = Broadcast::connection('reverb');
            if (! $broadcaster instanceof PusherBroadcaster) {
                throw new \RuntimeException('Reverb broadcaster is unavailable.');
            }

            $broadcaster->getPusher()->terminateUserConnections((string) $revocation->user_id);
            $revocation->delete();
        } catch (Throwable $exception) {
            $revocation->forceFill([
                'attempts' => min(65535, $revocation->attempts + 1),
                'last_error_code' => class_basename($exception),
            ])->save();

            throw $exception;
        }
    }
}

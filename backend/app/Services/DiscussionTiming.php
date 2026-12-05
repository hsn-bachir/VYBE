<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DiscussionTiming
{
    public static function mark(mixed $nonce, string $stage, ?float $timestamp = null): void
    {
        if (config('discussions.realtime.trace_latency') && is_string($nonce) && Str::isUuid($nonce)) {
            Log::info('Discussion latency', [
                'trace' => substr(hash('sha256', $nonce), 0, 20),
                'stage' => $stage,
                'unix_ms' => round(($timestamp ?? microtime(true)) * 1000, 3),
            ]);
        }
    }
}

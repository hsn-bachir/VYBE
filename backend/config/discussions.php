<?php

return [
    'realtime' => [
        // This is an operator-controlled readiness flag, not a live socket probe.
        'enabled' => (bool) env('DISCUSSION_REALTIME_ENABLED', false),
        'queue_connection' => env('DISCUSSION_BROADCAST_QUEUE_CONNECTION', 'database'),
        'queue' => env('DISCUSSION_BROADCAST_QUEUE', 'broadcasts'),
        'trace_latency' => (bool) env('DISCUSSION_TRACE_LATENCY', false),
    ],
];

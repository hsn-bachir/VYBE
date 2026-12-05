<?php

use App\Services\DiscussionRealtimeDeliveryGate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.connections.'.config('database.default'));
if (! app()->environment('testing') || DB::getDriverName() !== 'pgsql'
    || ! str_ends_with((string) ($connection['database'] ?? ''), '_test')
    || ! in_array((string) ($connection['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true)
    || ! empty($connection['url']) || env('VYBE_DISPOSABLE_TEST_DB') !== '1') {
    throw new RuntimeException('Discussion delivery workers require an explicitly disposable local PostgreSQL *_test database.');
}

$roomId = (int) ($argv[1] ?? 0);
$acquiredFile = $argv[2] ?? '';
$resultFile = $argv[3] ?? '';
DB::disconnect();
DB::reconnect();

try {
    $delivered = app(DiscussionRealtimeDeliveryGate::class)->deliver($roomId, function () use ($acquiredFile): void {
        touch($acquiredFile);
        usleep(700_000);
    });
    $result = ['ok' => true, 'delivered' => $delivered, 'finished_at' => microtime(true)];
} catch (Throwable $exception) {
    $result = ['ok' => false, 'error' => $exception::class.': '.$exception->getMessage()];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
DB::disconnect();

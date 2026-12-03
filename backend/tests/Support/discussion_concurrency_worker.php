<?php

use App\Models\User;
use App\Services\DiscussionRoomService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require dirname(__DIR__, 2).'/vendor/autoload.php';

$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$connection = config('database.connections.'.config('database.default'));
if (! app()->environment('testing') || DB::getDriverName() !== 'pgsql'
    || ! str_ends_with((string) ($connection['database'] ?? ''), '_test')
    || ! in_array((string) ($connection['host'] ?? ''), ['127.0.0.1', 'localhost', '::1'], true)
    || ! empty($connection['url']) || env('VYBE_DISPOSABLE_TEST_DB') !== '1') {
    throw new RuntimeException('Discussion concurrency workers require an explicitly disposable local PostgreSQL *_test database.');
}

$operation = $argv[1] ?? '';
$userId = (int) ($argv[2] ?? 0);
$targetId = (int) ($argv[3] ?? 0);
$extra = $operation === 'send' ? ($argv[4] ?? '') : null;
$startFile = $operation === 'send' ? ($argv[5] ?? '') : ($argv[4] ?? '');
$resultFile = $operation === 'send' ? ($argv[6] ?? '') : ($argv[5] ?? '');
$deadline = microtime(true) + 10;

do {
    clearstatcache(true, $startFile);
    if (file_exists($startFile)) {
        break;
    }
    if (microtime(true) >= $deadline) {
        file_put_contents($resultFile, json_encode(['ok' => false, 'error' => 'Concurrency barrier timed out.'], JSON_THROW_ON_ERROR));
        exit(1);
    }
    usleep(1_000);
} while (true);

config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'server-only-test-token']);
DB::disconnect();
DB::reconnect();

try {
    if ($operation === 'join') {
        Http::fake(['*' => Http::response(['data' => [
            'tmdb_id' => $targetId, 'title' => 'Concurrent Movie', 'original_title' => null,
            'overview' => null, 'poster_path' => null, 'backdrop_path' => null,
            'release_date' => null, 'runtime' => null, 'original_language' => 'en',
            'genres' => [], 'tmdb_rating' => null, 'tmdb_vote_count' => null,
        ], 'meta' => ['stale' => false]])]);
        [$room, , $created] = app(DiscussionRoomService::class)->join(User::query()->findOrFail($userId), $targetId);
        $result = ['ok' => true, 'room_id' => $room->id, 'created' => $created];
    } elseif ($operation === 'send') {
        [$message, $replay] = app(DiscussionRoomService::class)->send(
            User::query()->findOrFail($userId), $targetId, 'One durable concurrent message', $extra
        );
        $result = ['ok' => true, 'message_id' => $message->id, 'replay' => $replay];
    } else {
        throw new RuntimeException('Unknown discussion concurrency operation.');
    }
} catch (Throwable $exception) {
    $result = ['ok' => false, 'error' => $exception::class.': '.$exception->getMessage()];
}

file_put_contents($resultFile, json_encode($result, JSON_THROW_ON_ERROR));
DB::disconnect();

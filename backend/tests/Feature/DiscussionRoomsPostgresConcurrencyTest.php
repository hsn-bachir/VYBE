<?php

namespace Tests\Feature;

use App\Models\DiscussionMessage;
use App\Models\DiscussionRealtimeRevocation;
use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Models\User;
use App\Services\DiscussionRealtimeDeliveryGate;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class DiscussionRoomsPostgresConcurrencyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() !== 'pgsql') {
            $this->markTestSkipped('PostgreSQL concurrency verification only.');
        }
        if (! function_exists('proc_open')) {
            $this->markTestSkipped('Process execution is required for concurrency verification.');
        }
        $this->assertDisposableDatabase();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'server-only-test-token']);
        Http::preventStrayRequests();
    }

    public function test_concurrent_room_creation_and_nonce_replay_are_idempotent(): void
    {
        $tmdbId = 2_000_000_001;
        $users = User::factory()->count(2)->create();
        $userIds = $users->pluck('id')->all();
        $nonce = (string) Str::uuid();

        try {
            Http::fake(function ($request) use ($tmdbId) {
                return Http::response(['data' => [
                    'tmdb_id' => $tmdbId, 'title' => 'Concurrent Movie', 'original_title' => null,
                    'overview' => null, 'poster_path' => null, 'backdrop_path' => null,
                    'release_date' => null, 'runtime' => null, 'original_language' => 'en',
                    'genres' => [], 'tmdb_rating' => null, 'tmdb_vote_count' => null,
                ], 'meta' => ['stale' => false]]);
            });

            $joins = $this->runConcurrently([
                ['join', (string) $userIds[0], (string) $tmdbId],
                ['join', (string) $userIds[1], (string) $tmdbId],
            ]);
            $this->assertTrue($joins[0]['ok'], $joins[0]['error'] ?? 'First join process failed.');
            $this->assertTrue($joins[1]['ok'], $joins[1]['error'] ?? 'Second join process failed.');
            $this->assertSame($joins[0]['room_id'], $joins[1]['room_id']);
            $this->assertSame([false, true], collect($joins)->pluck('created')->sort()->values()->all());
            $this->assertSame(1, DiscussionRoom::query()->where('tmdb_id', $tmdbId)->count());
            $room = DiscussionRoom::query()->where('tmdb_id', $tmdbId)->firstOrFail();
            $this->assertSame(2, DiscussionRoomMember::query()->where('discussion_room_id', $room->id)->count());

            $sends = $this->runConcurrently([
                ['send', (string) $userIds[0], (string) $room->id, $nonce],
                ['send', (string) $userIds[0], (string) $room->id, $nonce],
            ]);
            $this->assertTrue($sends[0]['ok'], $sends[0]['error'] ?? 'First send process failed.');
            $this->assertTrue($sends[1]['ok'], $sends[1]['error'] ?? 'Second send process failed.');
            $this->assertSame($sends[0]['message_id'], $sends[1]['message_id']);
            $this->assertSame([false, true], collect($sends)->pluck('replay')->sort()->values()->all());
            $this->assertSame(1, DiscussionMessage::query()->where('discussion_room_id', $room->id)
                ->where('user_id', $userIds[0])->where('client_nonce', $nonce)->count());
        } finally {
            DiscussionMessage::query()->whereHas('room', fn ($query) => $query->where('tmdb_id', $tmdbId))->delete();
            DiscussionRoomMember::query()->whereHas('room', fn ($query) => $query->where('tmdb_id', $tmdbId))->delete();
            DiscussionRoom::query()->where('tmdb_id', $tmdbId)->delete();
            DB::table('collections')->whereIn('user_id', $userIds)->delete();
            User::query()->whereKey($userIds)->delete();
        }
    }

    public function test_global_revocation_commit_cannot_overtake_an_in_flight_delivery(): void
    {
        Queue::fake();
        config([
            'discussions.realtime.enabled' => true,
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.app_id' => 'postgres-test-app',
            'broadcasting.connections.reverb.key' => 'postgres-test-key',
            'broadcasting.connections.reverb.secret' => 'postgres-test-secret',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
            'reverb.apps.apps.0.allowed_origins' => ['localhost'],
        ]);
        $user = User::factory()->create();
        $room = DiscussionRoom::query()->create(['tmdb_id' => 2_000_000_002, 'created_by' => $user->id]);
        DiscussionRoomMember::query()->create([
            'discussion_room_id' => $room->id,
            'user_id' => $user->id,
            'status' => DiscussionRoomMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);
        $acquired = tempnam(sys_get_temp_dir(), 'vybe_m65_gate_');
        $result = tempnam(sys_get_temp_dir(), 'vybe_m65_gate_result_');
        $this->assertIsString($acquired);
        $this->assertIsString($result);
        unlink($acquired);
        $process = null;

        try {
            $process = proc_open([
                PHP_BINARY,
                base_path('tests/Support/discussion_delivery_gate_worker.php'),
                (string) $room->id,
                $acquired,
                $result,
            ], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path());
            $this->assertIsResource($process);
            fclose($pipes[0]);
            $deadline = microtime(true) + 5;
            while (! file_exists($acquired) && microtime(true) < $deadline) {
                usleep(10_000);
                clearstatcache(true, $acquired);
            }
            $this->assertFileExists($acquired, 'The delivery worker did not acquire the global and room locks.');

            $started = microtime(true);
            DB::transaction(function () use ($user): void {
                $user->forceFill(['account_status' => User::STATUS_DEACTIVATED])->save();
            }, 3);
            $elapsed = microtime(true) - $started;
            $this->assertGreaterThan(0.4, $elapsed, 'Revocation committed before the in-flight delivery released its gate.');

            $status = proc_get_status($process);
            $deadline = microtime(true) + 5;
            while ($status['running'] && microtime(true) < $deadline) {
                usleep(10_000);
                $status = proc_get_status($process);
            }
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
            $process = null;
            $this->assertSame(0, $status['exitcode'], trim($stderr."\n".$stdout));
            $worker = json_decode((string) file_get_contents($result), true, 512, JSON_THROW_ON_ERROR);
            $this->assertTrue($worker['ok'], $worker['error'] ?? 'Delivery worker failed.');
            $this->assertTrue($worker['delivered']);
            $this->assertDatabaseHas('discussion_realtime_revocations', [
                'scope_key' => "global:user:{$user->id}",
                'user_id' => $user->id,
            ]);

            $called = false;
            $delivered = app(DiscussionRealtimeDeliveryGate::class)
                ->deliver($room->id, function () use (&$called): void {
                    $called = true;
                });
            $this->assertFalse($delivered);
            $this->assertFalse($called);
        } finally {
            if (is_resource($process)) {
                proc_terminate($process);
            }
            foreach ([$acquired, $result] as $file) {
                if (is_string($file) && file_exists($file)) {
                    unlink($file);
                }
            }
            DiscussionRealtimeRevocation::query()->where('user_id', $user->id)->delete();
            DiscussionRoomMember::query()->where('discussion_room_id', $room->id)->delete();
            DiscussionRoom::query()->whereKey($room->id)->delete();
            DB::table('collections')->where('user_id', $user->id)->delete();
            User::query()->whereKey($user->id)->delete();
        }
    }

    /**
     * @param  list<list<string>>  $operations
     * @return list<array<string, mixed>>
     */
    private function runConcurrently(array $operations): array
    {
        $start = tempnam(sys_get_temp_dir(), 'vybe_m65_start_');
        if ($start === false) {
            $this->fail('Unable to allocate the concurrency barrier.');
        }
        unlink($start);
        $resultFiles = [];
        $processes = [];

        try {
            foreach ($operations as $index => $operation) {
                $resultFile = tempnam(sys_get_temp_dir(), 'vybe_m65_result_');
                if ($resultFile === false) {
                    $this->fail('Unable to allocate a concurrency result file.');
                }
                $resultFiles[$index] = $resultFile;
                $command = [PHP_BINARY, base_path('tests/Support/discussion_concurrency_worker.php'),
                    ...$operation, $start, $resultFile];
                $process = proc_open($command, [
                    0 => ['pipe', 'r'],
                    1 => ['pipe', 'w'],
                    2 => ['pipe', 'w'],
                ], $pipes, base_path());
                if (! is_resource($process)) {
                    $this->fail('Unable to start a concurrency worker.');
                }
                fclose($pipes[0]);
                $processes[] = ['process' => $process, 'pipes' => $pipes];
            }

            touch($start);
            foreach ($processes as $worker) {
                $deadline = microtime(true) + 20;
                do {
                    $status = proc_get_status($worker['process']);
                    if (! $status['running']) {
                        break;
                    }
                    if (microtime(true) >= $deadline) {
                        proc_terminate($worker['process']);
                        $this->fail('Concurrency worker timed out.');
                    }
                    usleep(10_000);
                } while (true);
                $stdout = stream_get_contents($worker['pipes'][1]);
                $stderr = stream_get_contents($worker['pipes'][2]);
                fclose($worker['pipes'][1]);
                fclose($worker['pipes'][2]);
                proc_close($worker['process']);
                $this->assertSame(0, $status['exitcode'], trim($stderr."\n".$stdout));
            }
            DB::disconnect();
            DB::reconnect();

            return array_map(function (string $file): array {
                $contents = file_get_contents($file);
                $this->assertIsString($contents);

                return json_decode($contents, true, 512, JSON_THROW_ON_ERROR);
            }, $resultFiles);
        } finally {
            if (file_exists($start)) {
                unlink($start);
            }
            foreach ($resultFiles as $file) {
                if (file_exists($file)) {
                    unlink($file);
                }
            }
        }
    }
}

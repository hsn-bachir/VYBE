<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AdminUserService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Redis\RedisManager;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Predis\Client;
use Tests\TestCase;

class RedisRuntimeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        if (getenv('VYBE_DISPOSABLE_REDIS') !== '1') {
            $this->markTestSkipped('Requires an explicitly disposable Redis instance.');
        }
        $this->assertSame('redis-coordination', config('cache.limiter'), 'Set CACHE_STORE=redis before booting Core.');
        foreach (['cache' => 1, 'sessions' => 2, 'coordination' => 3] as $connection => $database) {
            $config = config('database.redis.'.$connection);
            $this->assertSame('127.0.0.1', $config['host']);
            $this->assertSame(56380, $config['port']);
            $this->assertSame($database, $config['database']);
        }

        config([
            'firebase_auth.mode' => 'legacy',
            'cache.default' => 'redis',
            'cache.limiter' => 'redis-coordination',
            'session.driver' => 'redis',
            'session.connection' => 'sessions',
            'session.store' => 'redis',
            'session.cookie' => 'vybe_core_redis_test',
            'session.prefix' => 'runtime-test:',
            'session.lifetime' => 1,
        ]);
    }

    public function test_login_ttl_logout_and_cache_clear_use_isolated_redis_databases(): void
    {
        $actor = User::factory()->create();
        $session = $this->login($actor);
        $historyKey = 'runtime-test:'.$session;
        $sessions = Redis::connection('sessions');
        $this->assertGreaterThan(0, $sessions->ttl($historyKey));
        $this->assertLessThanOrEqual(60, $sessions->ttl($historyKey));

        $key = 'redis-test:'.Str::uuid();
        $catalog = new Client(['host' => '127.0.0.1', 'port' => 56380, 'database' => 4]);
        $catalog->setex($key, 60, 'catalog');
        Cache::put($key, 'core', 60);
        RateLimiter::hit($key, 60);
        $lock = Cache::lock($key.':lock', 60);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('cache:clear')->assertSuccessful();
            $this->assertNull(Cache::get($key));
            $this->assertSame('catalog', $catalog->get($key));
            $this->assertSame(1, (int) RateLimiter::attempts($key));
            $this->assertTrue($lock->isOwnedByCurrentProcess());
            $this->freshRequest($session);
            $this->getJson('/api/v1/auth/me')->assertOk()->assertJsonPath('data.id', $actor->id);
        } finally {
            $lock->release();
            RateLimiter::clear($key);
            $catalog->del($key);
        }

        $this->freshRequest($session);
        $this->postJson('/api/v1/auth/logout')->assertNoContent();
        $this->assertSame(-2, $sessions->ttl($historyKey));
        $this->freshRequest($session);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();

        $expiring = $this->login($actor);
        $sessions->expire('runtime-test:'.$expiring, 0);
        $this->freshRequest($expiring);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_redis_session_cannot_return_after_account_restoration_or_role_change(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $actor = User::factory()->create(['remember_token' => 'old-remember-token']);
        $old = $this->login($actor);
        $management = app(AdminUserService::class);

        $management->status($admin, $actor->id, 'banned', 'Redis verification');
        $this->freshRequest($old);
        $this->getJson('/api/v1/auth/me')->assertForbidden();
        $management->status($admin, $actor->id, 'active', 'Redis verification');
        $this->assertNotSame('old-remember-token', $actor->fresh()->getRememberToken());

        $this->freshRequest($old);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $new = $this->login($actor);
        $management->role($admin, $actor->id, 'moderator', 'Redis verification');
        $this->freshRequest($new);
        $this->getJson('/api/v1/auth/me')->assertUnauthorized();
        $fresh = $this->login($actor);
        $this->freshRequest($fresh);
        $this->getJson('/api/v1/me/access')->assertOk()->assertJsonPath('data.role', 'moderator');
        Redis::connection('sessions')->del('runtime-test:'.$fresh);
    }

    public function test_other_process_observes_throttle_counters_and_expiring_lock(): void
    {
        $key = 'redis-process-test:'.Str::uuid();
        RateLimiter::hit($key, 60);
        $lock = Cache::lock($key.':lock', 30);
        $this->assertTrue($lock->get());

        $this->assertSame('1:held', $this->probe($key));
        Redis::connection('coordination')->expire(config('cache.prefix').$key.':lock', 1);
        sleep(2);
        $this->assertSame('1:available', $this->probe($key));
        RateLimiter::clear($key);
    }

    public function test_unavailable_redis_returns_safe_error_before_authentication(): void
    {
        config(['database.redis.sessions.port' => 1]);
        Redis::swap(new RedisManager($this->app, 'predis', config('database.redis')));

        $this->getJson('/api/v1/auth/me')
            ->assertStatus(503)
            ->assertJsonPath('code', 'REDIS_UNAVAILABLE')
            ->assertJsonMissingPath('exception');
    }

    public function test_cutover_and_rollback_cannot_restore_a_legacy_database_cookie(): void
    {
        $actor = User::factory()->create();
        config(['session.driver' => 'database', 'session.connection' => null, 'session.cookie' => 'vybe_legacy_cookie']);
        $this->freshRequest(Str::random(40));
        $login = $this->postJson('/api/v1/auth/login', ['email' => $actor->email, 'password' => 'password'])->assertOk();
        $legacy = $login->getCookie('vybe_legacy_cookie', false)->getValue();
        $legacyId = $login->getCookie('vybe_legacy_cookie')->getValue();
        $this->assertDatabaseHas('sessions', ['id' => $legacyId, 'user_id' => $actor->id]);

        foreach (['redis' => 'vybe_new_redis_epoch', 'database' => 'vybe_new_database_epoch'] as $driver => $cookie) {
            config(['session.driver' => $driver, 'session.connection' => $driver === 'redis' ? 'sessions' : null, 'session.cookie' => $cookie]);
            $this->freshRequest(Str::random(40));
            $this->withUnencryptedCookie('vybe_legacy_cookie', $legacy)->withUnencryptedCookie($cookie, $legacy)
                ->getJson('/api/v1/auth/me')->assertUnauthorized();
            $this->assertDatabaseHas('sessions', ['id' => $legacyId, 'user_id' => $actor->id]);
        }
    }

    public function test_dedicated_queues_are_readable_from_postgresql_with_redis_active(): void
    {
        $queue = Queue::connection('database');
        foreach (['broadcasts', 'sentiment'] as $name) {
            $queue->push(new RedisRuntimeQueueFixture, '', $name);
            $this->assertDatabaseHas('jobs', ['queue' => $name, 'attempts' => 0]);
            $job = $queue->pop($name);
            $this->assertNotNull($job);
            $this->assertSame($name, $job->getQueue());
            $job->delete();
            $this->assertDatabaseMissing('jobs', ['queue' => $name]);
        }
    }

    public function test_redis_broadcast_queue_is_isolated_and_keeps_delayed_retries(): void
    {
        $this->assertSame('127.0.0.1', config('database.redis.broadcasts.host'));
        $this->assertSame(56380, config('database.redis.broadcasts.port'));
        $this->assertSame(6, config('database.redis.broadcasts.database'));
        $queue = Queue::connection('redis-broadcasts');
        $name = 'broadcast-test-'.Str::uuid();

        try {
            DB::transaction(function () use ($queue, $name): void {
                $queue->push(new RedisRuntimeQueueFixture, '', $name);
                $this->assertSame(0, $queue->size($name));
            });

            $this->artisan('cache:clear')->assertSuccessful();
            $this->assertDatabaseMissing('jobs', ['queue' => $name]);
            $this->assertSame(1, $queue->size($name));
            $job = $queue->pop($name);
            $this->assertNotNull($job);
            $this->assertSame(1, $job->attempts());

            $job->release(1);
            $this->assertSame(1, $queue->size($name));
            $job = $queue->pop($name) ?? $queue->pop($name);
            $this->assertNotNull($job);
            $this->assertSame(2, $job->attempts());
            $job->delete();
            $this->assertSame(0, $queue->size($name));
        } finally {
            $queue->clear($name);
        }
    }

    private function login(User $user): string
    {
        $this->freshRequest(Str::random(40));

        return $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()->getCookie(config('session.cookie'))->getValue();
    }

    private function freshRequest(string $session): void
    {
        Auth::forgetGuards();
        app('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->withCredentials()->withCookie(config('session.cookie'), $session);
    }

    private function probe(string $key): string
    {
        $code = <<<'PHP'
            require 'vendor/autoload.php';
            $app = require 'bootstrap/app.php';
            $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
            config(['cache.default' => 'redis', 'cache.limiter' => 'redis-coordination']);
            if (config('database.redis.coordination.host') !== '127.0.0.1'
                || config('database.redis.coordination.port') !== 56380) {
                exit(2);
            }
            $lock = Illuminate\Support\Facades\Cache::lock($argv[1].':lock', 10);
            $attempts = Illuminate\Support\Facades\RateLimiter::attempts($argv[1]);
            if ($lock->get()) {
                $lock->release();
                echo $attempts.':available';
            } else {
                echo $attempts.':held';
            }
            PHP;
        $process = proc_open([PHP_BINARY, '-r', $code, $key], [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, base_path());
        $this->assertIsResource($process);
        fclose($pipes[0]);
        $output = stream_get_contents($pipes[1]);
        $error = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), $error);

        return $output;
    }
}

class RedisRuntimeQueueFixture implements ShouldQueue
{
    public function handle(): void {}
}

<?php

namespace Tests\Feature;

use App\Models\Movie;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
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
        foreach (['cache' => 4, 'coordination' => 5] as $connection => $database) {
            $config = config('database.redis.'.$connection);
            $this->assertSame('127.0.0.1', $config['host']);
            $this->assertSame(56380, $config['port']);
            $this->assertSame($database, $config['database']);
        }

        config([
            'cache.default' => 'redis',
            'cache.coordination' => 'redis-coordination',
            'catalog.internal_token' => 'catalog-redis-test',
            'catalog.tmdb_token' => 'provider-redis-test',
        ]);
        Http::preventStrayRequests();
    }

    public function test_catalog_cache_clear_preserves_core_cache_and_catalog_coordination(): void
    {
        $key = 'catalog-redis-test:'.Str::uuid();
        $core = new Client(['host' => '127.0.0.1', 'port' => 56380, 'database' => 1]);
        $core->setex($key, 60, 'core');
        $coordination = Cache::store('redis-coordination');
        $coordination->put($key, 'cooldown', 60);
        Cache::put($key, 'catalog', 60);
        $lock = Cache::lock($key.':lock', 60);
        $this->assertTrue($lock->get());

        try {
            $this->artisan('cache:clear')->assertSuccessful();
            $this->assertNull(Cache::get($key));
            $this->assertSame('core', $core->get($key));
            $this->assertSame('cooldown', $coordination->get($key));
            $this->assertTrue($lock->isOwnedByCurrentProcess());
        } finally {
            $lock->release();
            $coordination->forget($key);
            $core->del($key);
        }
    }

    public function test_independent_catalog_connection_prevents_concurrent_refresh_and_retains_cooldown(): void
    {
        $id = random_int(1_500_000_000, 2_000_000_000);
        Movie::create(['tmdb_id' => $id, 'title' => 'Stale', 'metadata_fetched_at' => now()->subDays(8)]);
        $client = new Client(['host' => '127.0.0.1', 'port' => 56380, 'database' => 5]);
        $lease = 'vybe-catalog:'.config('cache.prefix').'catalog:detail:lock:'.$id;
        $client->setex($lease, 60, 'independent-catalog-worker');
        $this->withHeader('X-VYBE-Service-Token', 'catalog-redis-test');
        Http::fake(['api.themoviedb.org/3/movie/*' => Http::response(['id' => $id, 'title' => 'Fresh', 'runtime' => 100, 'genres' => []])]);

        try {
            $this->getJson('/api/internal/v1/movies/'.$id)
                ->assertOk()->assertJsonPath('meta.stale', true);
            $this->postJson('/api/internal/v1/movies/manage/'.$id.'/refresh')->assertStatus(409);
            Http::assertNothingSent();
        } finally {
            $client->del($lease);
        }

        $this->postJson('/api/internal/v1/movies/manage/'.$id.'/refresh')->assertOk();
        $this->assertDatabaseHas('movies', ['tmdb_id' => $id, 'title' => 'Fresh']);
        $this->artisan('cache:clear')->assertSuccessful();
        $this->postJson('/api/internal/v1/movies/manage/'.$id.'/refresh')->assertStatus(409);
        Http::assertSentCount(1);
        Cache::store('redis-coordination')->forget('catalog:detail:cooldown:'.$id);
    }

    public function test_failed_coordination_returns_503_without_refreshing_persisted_metadata(): void
    {
        config(['database.redis.coordination.port' => 1]);
        $movie = Movie::create(['tmdb_id' => 550, 'title' => 'Stale', 'metadata_fetched_at' => now()->subDays(8)]);
        Http::fake();

        $this->withHeader('X-VYBE-Service-Token', 'catalog-redis-test')
            ->postJson('/api/internal/v1/movies/manage/550/refresh')
            ->assertStatus(503)->assertJsonPath('code', 'REDIS_UNAVAILABLE');
        $this->assertSame('Stale', $movie->fresh()->title);
        Http::assertNothingSent();
    }
}

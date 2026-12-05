<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Recommendations\PreferenceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class RecommendationsTest extends TestCase
{
    use RefreshDatabase;

    private function feature(int $id, array $sources = []): array
    {
        return ['movie' => ['tmdb_id' => $id, 'title' => 'Fixture '.$id, 'overview' => null, 'poster_path' => '/poster.jpg', 'backdrop_path' => null, 'release_date' => '2020-01-01', 'tmdb_rating' => 8.0, 'tmdb_vote_count' => 500],
            'genres' => [['id' => 18, 'name' => 'Drama']], 'actors' => [['id' => 10, 'name' => 'Actor']], 'writers' => [['id' => 11, 'name' => 'Writer']], 'directors' => [['id' => 12, 'name' => 'Director']],
            'sources' => $sources];
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        Http::preventStrayRequests();
        Http::fake(function ($request) {
            $ids = $request['reference_ids'] ?? range(1, 60);

            return Http::response(['data' => array_map(fn ($id) => $this->feature($id, $request['sources'] ?? []), $ids), 'meta' => ['partial' => false]]);
        });
    }

    public function test_auth_verification_account_access_and_private_headers(): void
    {
        $url = '/api/v1/me/recommendations';
        $this->getJson($url)->assertUnauthorized();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->getJson($url)->assertForbidden();
        $user->forceFill(['email_verified_at' => now()])->save();
        $this->actingAs($user)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('meta.personalized', false);
        $user->forceFill(['account_status' => 'banned'])->save();
        $this->actingAs($user)->getJson($url)->assertForbidden();
    }

    public static function lovedReferenceOrders(): array
    {
        return ['first film strongest' => [5, 4], 'second film strongest' => [4, 5]];
    }

    #[DataProvider('lovedReferenceOrders')]
    public function test_all_exclusions_cache_revision_signals_and_cross_user_isolation(int $firstRating, int $secondRating): void
    {
        $user = User::factory()->create();
        $user->movieRatings()->create(['tmdb_id' => 1, 'rating' => $firstRating]);
        $user->movieRatings()->create(['tmdb_id' => 2, 'rating' => $secondRating]);
        $user->watchlistEntries()->create(['tmdb_id' => 3]);
        $user->watchedMovies()->create(['tmdb_id' => 4, 'watched_at' => now()]);
        $collection = $user->collections()->create(['name' => 'Test']);
        $collection->movies()->create(['tmdb_id' => 5]);
        $favorite = $user->collections()->where('system_key', 'favorites')->firstOrFail();
        $favorite->movies()->create(['tmdb_id' => 6]);
        $user->movieRatings()->create(['tmdb_id' => 6, 'rating' => 1]);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $activity = app(PreferenceService::class)->activity($user);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame(hash('sha256', json_encode([
            [1 => $firstRating, 2 => $secondRating, 6 => 1], [3], [4],
            [['tmdb_id' => 5, 'system_key' => null], ['tmdb_id' => 6, 'system_key' => 'favorites']],
        ])), $activity['revision']);
        $this->assertEquals(-1, $activity['signals'][6]);
        $this->assertArrayNotHasKey(5, $activity['signals']);
        $first = $this->actingAs($user)->getJson('/api/v1/me/recommendations')->assertOk()->assertJsonPath('meta.personalized', true);
        $this->assertCount(6, $first->json('data.sections'));
        // Opposite signal orders exercise both rotating references without changing the clock.
        $loved = array_values(array_filter($first->json('data.sections'), fn ($section) => $section['id'] === 'loved'));
        $this->assertCount(1, $loved);
        Http::assertSent(fn ($request) => count(array_filter($request['sources'] ?? [], fn ($source) => $source['kind'] === 'similar' && in_array($source['id'], [1, 2], true)
            && $loved[0]['title'] === 'Because You Loved Fixture '.$source['id'])) === 1);
        foreach ($first->json('data.sections') as $section) {
            $this->assertEmpty(array_intersect(range(1, 6), array_column($section['movies'], 'tmdb_id')));
        }
        $calls = count(Http::recorded());
        $this->getJson('/api/v1/me/recommendations')->assertOk();
        Http::assertSentCount($calls);
        $user->watchedMovies()->create(['tmdb_id' => 7, 'watched_at' => now()]);
        $next = $this->getJson('/api/v1/me/recommendations')->assertOk();
        foreach ($next->json('data.sections') as $section) {
            $this->assertNotContains(7, array_column($section['movies'], 'tmdb_id'));
        }
        $other = User::factory()->create();
        $response = $this->actingAs($other)->getJson('/api/v1/me/recommendations')->assertOk()->assertJsonPath('meta.personalized', false);
        $this->assertContains(1, array_column($response->json('data.sections.0.movies'), 'tmdb_id'));
    }

    public function test_cold_warm_measurements_and_constant_query_count(): void
    {
        $stages = [];
        Log::listen(function ($event) use (&$stages) {
            if ($event->message === 'Recommendation stages') {
                $stages[] = $event->context;
            }
        });
        $user = User::factory()->create();
        $this->actingAs($user);
        DB::enableQueryLog();
        $start = hrtime(true);
        $coldResponse = $this->getJson('/api/v1/me/recommendations')->assertOk();
        $cold = (hrtime(true) - $start) / 1e6;
        $coldQueries = count(DB::getQueryLog());
        $revision = app(PreferenceService::class)->activity($user)['revision'];
        Cache::forget('recommendations:v1:'.$user->id.':'.$revision.':preferences');
        DB::flushQueryLog();
        $start = hrtime(true);
        $this->getJson('/api/v1/me/recommendations')->assertOk()->assertExactJson($coldResponse->json());
        Http::assertSentCount(2);
        $warm = (hrtime(true) - $start) / 1e6;
        $warmQueries = count(DB::getQueryLog());
        $this->assertLessThanOrEqual(12, $warmQueries);
        fwrite(STDOUT, sprintf("\nFYP fake-HTTP SQLite benchmark: cold %.2fms/%d SQL; warm %.2fms/%d SQL\n", $cold, $coldQueries, $warm, $warmQueries));
        fwrite(STDOUT, json_encode($stages)."\n");
    }

    public function test_final_candidate_check_observes_saves_during_catalog_fetch(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $other->watchlistEntries()->create(['tmdb_id' => 2]);
        $collection = $user->collections()->create(['name' => 'New saves']);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(function ($request) use ($collection) {
            if (isset($request['reference_ids'])) {
                return Http::response(['data' => [], 'meta' => ['partial' => false]]);
            }
            $collection->movies()->create(['tmdb_id' => 1]);

            return Http::response(['data' => [$this->feature(1), $this->feature(2)], 'meta' => ['partial' => false]]);
        });

        $this->actingAs($user)->getJson('/api/v1/me/recommendations')->assertOk()
            ->assertJsonCount(1, 'data.sections.0.movies')
            ->assertJsonPath('data.sections.0.movies.0.tmdb_id', 2);
        Http::assertSentCount(2);
    }

    public function test_provider_failure_is_bounded_and_safe(): void
    {
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 503)]);
        $this->actingAs(User::factory()->create())->getJson('/api/v1/me/recommendations')->assertStatus(503);
        Http::assertSentCount(1);
    }

    public function test_mutation_during_candidate_retrieval_cannot_bypass_final_exclusions(): void
    {
        $user = User::factory()->create();
        Http::swap(new Factory);
        Http::fake(function ($request) use ($user) {
            if (! isset($request['reference_ids'])) {
                $user->watchedMovies()->firstOrCreate(['tmdb_id' => 1], ['watched_at' => now()]);
            }

            return Http::response(['data' => array_map($this->feature(...), isset($request['reference_ids']) ? [] : range(1, 20)), 'meta' => ['partial' => false]]);
        });
        $response = $this->actingAs($user)->getJson('/api/v1/me/recommendations')->assertOk();
        $this->assertNotContains(1, array_column($response->json('data.sections.0.movies'), 'tmdb_id'));
    }

    public function test_revisions_follow_rating_updates_deletion_and_library_removal(): void
    {
        $user = User::factory()->create();
        $preferences = app(PreferenceService::class);
        $user->movieRatings()->create(['tmdb_id' => 1, 'rating' => 3]);
        $neutral = $preferences->activity($user);
        $this->assertArrayNotHasKey(1, $neutral['signals']);
        $user->movieRatings()->where('tmdb_id', 1)->update(['rating' => 2]);
        $negative = $preferences->activity($user);
        $this->assertEquals(-.6, $negative['signals'][1]);
        $this->assertNotSame($neutral['revision'], $negative['revision']);
        $user->movieRatings()->delete();
        $this->assertNotContains(1, $preferences->activity($user)['excluded']);
        $user->watchlistEntries()->create(['tmdb_id' => 1]);
        $this->assertEquals(.2, $preferences->activity($user)['signals'][1]);
        $user->watchlistEntries()->delete();
        $user->watchedMovies()->create(['tmdb_id' => 1, 'watched_at' => now()]);
        $this->assertEquals(.05, $preferences->activity($user)['signals'][1]);
    }
}

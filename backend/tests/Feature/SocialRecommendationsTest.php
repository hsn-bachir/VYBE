<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Cache\RedisStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class SocialRecommendationsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/me/recommendations/social';

    protected function setUp(): void
    {
        parent::setUp();
        // Database rollback does not remove public movie summaries from Redis.
        // Give each test its own cache namespace while preserving real Redis behavior.
        $store = Cache::getStore();
        if ($store instanceof RedisStore) {
            $store->setPrefix($store->getPrefix().'social-recommendations-'.Str::uuid().'-');
        }
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-token']);
        Http::preventStrayRequests();
    }

    private function watched(User $user, int $id, int $days = 0): void
    {
        $user->watchedMovies()->create(['tmdb_id' => $id, 'watched_at' => now('UTC')->subDays($days)]);
    }

    private function follow(User $viewer, User $actor): void
    {
        UserFollow::create(['follower_id' => $viewer->id, 'followed_id' => $actor->id]);
    }

    private function share(User $actor, bool $share = true): void
    {
        $this->signIn($actor)->patchJson('/api/v1/me/activity-privacy', ['share_watched' => $share])
            ->assertOk()->assertJsonPath('data.share_watched', $share);
    }

    private function signIn(User $user): static
    {
        Auth::forgetGuards();

        return $this->actingAs($user, 'web');
    }

    private function catalog(?callable $during = null): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['catalog.test/*' => function ($request) use ($during) {
            $during?->__invoke();
            $ids = $request['tmdb_ids'];
            $movies = array_map(fn ($id) => ['tmdb_id' => $id, 'title' => 'Film '.$id, 'overview' => null,
                'poster_path' => '/poster.jpg', 'backdrop_path' => null, 'release_date' => null,
                'tmdb_rating' => 8.0, 'tmdb_vote_count' => 100], $ids);

            return Http::response(['data' => $movies, 'meta' => ['requested_count' => count($ids),
                'returned_count' => count($ids), 'missing_tmdb_ids' => []]]);
        }]);
    }

    public function test_distinct_followed_public_eligible_watches_are_batched_and_ranked(): void
    {
        $this->freezeTime();
        $this->getJson(self::URL)->assertUnauthorized();
        [$viewer, $first, $second, $private, $unrelated, $restricted] = User::factory()->count(6)->create()->all();
        foreach ([$first, $second, $private, $restricted] as $actor) {
            $this->follow($viewer, $actor);
        }
        $this->watched($first, 99);
        foreach ([$first, $second, $unrelated, $restricted] as $actor) {
            $this->share($actor);
        }
        $restricted->forceFill(['account_status' => User::STATUS_RESTRICTED])->save();
        foreach ([[$first, 3, 2], [$second, 3, 5], [$first, 2, 1], [$second, 1, 1],
            [$first, 7, 31], [$restricted, 91, 0], [$unrelated, 92, 0], [$private, 93, 0],
            [$first, 8, 0], [$viewer, 8, 0]] as [$actor, $id, $days]) {
            $this->watched($actor, $id, $days);
        }
        $this->catalog();
        $result = $this->signIn($viewer)->getJson(self::URL)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([3, 1, 2], array_column(array_column($result->json('data'), 'movie'), 'tmdb_id'));
        $this->assertSame([2, 1, 1], array_column($result->json('data'), 'watched_by'));
        $this->assertSame(['movie', 'watched_by'], array_keys($result->json('data.0')));
        $this->getJson(self::URL)->assertExactJson($result->json());
        $this->share($first, false);
        $this->signIn($viewer)->getJson(self::URL)->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.watched_by', 1);
        Http::assertSentCount(1);
        $this->signIn($unrelated)->getJson(self::URL)->assertExactJson(['data' => [], 'meta' => ['metadata_unavailable' => false]]);
    }

    public function test_catalog_delay_cannot_reveal_revoked_opt_in_or_unfollowed_activity(): void
    {
        [$viewer, $actor, $other] = User::factory()->count(3)->create()->all();
        foreach ([$actor, $other] as $following) {
            $this->follow($viewer, $following);
            $this->share($following);
            $this->watched($following, 10);
        }
        $this->watched($actor, 11);
        $this->catalog(function () use ($viewer, $other, $actor) {
            UserFollow::query()->where('follower_id', $viewer->id)->where('followed_id', $other->id)->delete();
            DB::table('user_activity_settings')->where('user_id', $actor->id)->update(['share_watched_after_id' => null]);
        });
        $this->signIn($viewer)->getJson(self::URL)->assertJsonCount(0, 'data');
        $this->share($actor);
        $this->watched($actor, 12);
        $this->catalog();
        $this->signIn($viewer)->getJson(self::URL)->assertJsonCount(1, 'data')->assertJsonPath('data.0.movie.tmdb_id', 12);
        $actor->watchedMovies()->where('tmdb_id', 12)->delete();
        $this->getJson(self::URL)->assertJsonCount(0, 'data');
    }

    public function test_catalog_errors_are_independent_and_results_have_a_hard_cap(): void
    {
        [$viewer, $actor] = User::factory()->count(2)->create()->all();
        $this->follow($viewer, $actor);
        $this->share($actor);
        foreach (range(1, 42) as $id) {
            $this->watched($actor, $id);
        }
        Http::fake(['catalog.test/*' => Http::response([], 503)]);
        $this->signIn($viewer)->getJson(self::URL)->assertExactJson(['data' => [], 'meta' => ['metadata_unavailable' => true]]);
        $this->catalog();
        $this->getJson(self::URL)->assertJsonCount(12, 'data');
        Http::assertSent(fn ($request) => count($request['tmdb_ids']) === 36);
    }
}

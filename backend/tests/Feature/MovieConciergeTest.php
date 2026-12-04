<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MovieConciergeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/me/movie-concierge';

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-token',
            'concierge.key' => null, 'concierge.endpoint' => 'https://concierge.test/v1/chat/completions']);
        Http::preventStrayRequests();
    }

    private function movie(int $id): array
    {
        return ['tmdb_id' => $id, 'title' => 'Verified '.$id, 'overview' => null, 'poster_path' => '/poster.jpg',
            'backdrop_path' => null, 'release_date' => '2024-01-01', 'tmdb_rating' => 8.0, 'tmdb_vote_count' => 100];
    }

    private function catalog(): array
    {
        return ['data' => [$this->movie(441), $this->movie(442)], 'meta' => ['page' => 1, 'total_pages' => 1, 'total_results' => 2]];
    }

    private function intent(array $values = []): array
    {
        return $values + ['mode' => 'discover', 'subject' => null, 'genres' => ['comedy'], 'runtime_max' => 89,
            'runtime_min' => null, 'year_from' => 2021, 'year_to' => null, 'rating_min' => null,
            'unwatched' => true, 'exclude_titles' => [], 'limited' => false];
    }

    public function test_missing_key_basic_mode_keeps_follow_up_filters_and_excludes_own_watched_movies(): void
    {
        $this->postJson(self::URL, ['prompt' => 'Thrillers'])->assertUnauthorized();
        $first = User::factory()->create();
        $other = User::factory()->create();
        $first->watchedMovies()->create(['tmdb_id' => 441, 'watched_at' => now()]);
        Http::fake(['catalog.test/*' => Http::response($this->catalog())]);
        $body = ['prompt' => 'Only movies after 2020 that I haven’t watched yet', 'context' => ['Recommend a comedy under 90 minutes']];
        $this->actingAs($first, 'web')->postJson(self::URL, $body)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('meta.interpreter', 'basic')->assertJsonCount(1, 'data.movies')->assertJsonPath('data.movies.0.tmdb_id', 442);
        Auth::forgetGuards();
        $this->actingAs($other, 'web')->postJson(self::URL, $body)->assertJsonCount(2, 'data.movies');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'runtime_max=89')
            && str_contains($request->url(), 'year_from=2021') && str_contains(urldecode($request->url()), 'genres[0]=35'));
    }

    public function test_provider_interprets_and_catalog_supplies_all_verified_cards(): void
    {
        config(['concierge.key' => 'fixture-key']);
        $user = User::factory()->create();
        Http::fake(['concierge.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode($this->intent())]]]]),
            'catalog.test/*' => Http::response($this->catalog())]);
        $this->actingAs($user, 'web')->postJson(self::URL, ['context' => ['Recommend a comedy'], 'prompt' => 'Shorter and newer'])
            ->assertOk()->assertJsonPath('meta.interpreter', 'ai')->assertJsonPath('data.movies.0.title', 'Verified 441');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'concierge.test')
            && $request['response_format']['json_schema']['strict'] === true
            && $request['messages'][1]['content'] === 'Recommend a comedy'
            && ! str_contains($request->body(), $user->email));
        Http::assertSentCount(2);
    }

    public function test_invalid_provider_output_timeout_and_quota_never_reach_catalog(): void
    {
        config(['concierge.key' => 'fixture-key']);
        Http::fake(['concierge.test/*' => Http::sequence()
            ->push(['choices' => [['message' => ['content' => json_encode($this->intent() + ['movie_ids' => [1]])]]]])
            ->pushStatus(429)
            ->pushFailedConnection()]);
        $this->actingAs(User::factory()->create(), 'web');
        foreach (range(1, 3) as $_) {
            $this->postJson(self::URL, ['prompt' => 'Find a comedy'])->assertStatus(503)->assertJsonPath('code', 'CONCIERGE_AI_UNAVAILABLE');
        }
        Http::assertSentCount(3);
    }

    public function test_request_limits_and_unsupported_prompts(): void
    {
        $this->actingAs(User::factory()->unverified()->create(), 'web')->postJson(self::URL, ['prompt' => 'Thrillers'])->assertForbidden();
        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(), 'web')->postJson(self::URL, ['prompt' => str_repeat('x', 401)])->assertUnprocessable();
        Http::fake();
        $this->postJson(self::URL, ['prompt' => 'Calculate my taxes'])->assertOk()->assertJsonCount(0, 'data.movies');
        for ($i = 0; $i < 6; $i++) {
            $this->postJson(self::URL, ['prompt' => 'Try a different task'])->assertOk();
        }
        $this->postJson(self::URL, ['prompt' => 'Thrillers'])->assertTooManyRequests();
        Http::assertNothingSent();
    }
}

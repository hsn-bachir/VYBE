<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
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

    private function detail(int $id, ?int $runtime = 150): array
    {
        return ['data' => $this->movie($id) + ['original_title' => null, 'runtime' => $runtime, 'original_language' => 'en',
            'genres' => [['id' => 878, 'name' => 'Science Fiction']]], 'meta' => ['stale' => false]];
    }

    private function experience(int $id): array
    {
        return ['data' => ['tmdb_id' => $id, 'tagline' => null, 'trailer' => null, 'related' => [$this->movie($id), $this->movie(442)],
            'directors' => [['tmdb_id' => 83, 'name' => 'Verified director']], 'cast' => []], 'meta' => ['stale' => false]];
    }

    public function test_context_is_only_resolved_for_a_movie_reference_and_never_substitutes_an_explicit_title(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        Http::fake([
            'catalog.test/*/550/experience' => Http::response($this->experience(550)),
            'catalog.test/*/550' => Http::response($this->detail(550)),
            'catalog.test/*/441/experience' => Http::response($this->experience(441)),
            'catalog.test/*/search*' => Http::response($this->catalog()),
            'catalog.test/*/discover*' => Http::response($this->catalog()),
        ]);
        $this->postJson(self::URL, ['prompt' => 'Recommend a comedy', 'context_movie_id' => 801])
            ->assertOk()->assertJsonMissingPath('data.reference_movie');
        $this->postJson(self::URL, ['prompt' => 'Find something similar to Verified 441.', 'context_movie_id' => 550])
            ->assertOk()->assertJsonPath('data.reference_movie.tmdb_id', 441)->assertJsonCount(1, 'data.movies');
        $this->postJson(self::URL, ['prompt' => 'Find something similar', 'context_movie_id' => 550])
            ->assertOk()->assertJsonPath('data.reference_movie', ['tmdb_id' => 550, 'title' => 'Verified 550'])
            ->assertJsonPath('data.movies.0.tmdb_id', 442)->assertJsonCount(1, 'data.movies');
        Http::assertNotSent(fn ($request) => str_ends_with($request->url(), '/801'));
        Http::assertSentCount(5);
    }

    public function test_relative_runtime_uses_verified_reference_duration_and_invalid_references_are_safe(): void
    {
        Http::fake([
            'catalog.test/*/550' => Http::response($this->detail(550)),
            'catalog.test/*/590' => Http::response(['code' => 'MOVIE_NOT_FOUND'], 404),
            'catalog.test/*/551' => Http::response($this->detail(559)),
            'catalog.test/*/discover*' => Http::response($this->catalog()),
        ]);
        $this->actingAs(User::factory()->create(), 'web');
        $this->postJson(self::URL, ['prompt' => 'Something like this but shorter', 'context_movie_id' => -1])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson(self::URL, ['prompt' => 'Something like this but shorter', 'context_movie_id' => 550])
            ->assertOk()->assertJsonPath('data.reference_movie.tmdb_id', 550);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'runtime_max=149') && str_contains(urldecode($request->url()), 'genres[0]=878'));
        $this->postJson(self::URL, ['prompt' => 'Find something similar', 'context_movie_id' => 590])
            ->assertOk()->assertJsonCount(0, 'data.movies')->assertJsonMissingPath('data.reference_movie');
        $this->postJson(self::URL, ['prompt' => 'Find something similar', 'context_movie_id' => 551])
            ->assertServiceUnavailable()->assertJsonPath('code', 'CONCIERGE_SOURCE_UNAVAILABLE');
    }

    public function test_context_director_resolution_uses_verified_catalog_ids_and_checks_candidate_credits(): void
    {
        $movie = ['movie' => $this->movie(442), 'genres' => [], 'actors' => [], 'writers' => [], 'sources' => []];
        Http::fake([
            'catalog.test/*/550' => Http::response($this->detail(550)),
            'catalog.test/*/550/experience' => Http::response($this->experience(550)),
            'catalog.test/*/recommendation-candidates' => Http::response(['data' => [
                $movie + ['directors' => [['id' => 83, 'name' => 'Verified director']]],
                ['movie' => $this->movie(443)] + $movie + ['directors' => [['id' => 99, 'name' => 'Verified director']]],
            ], 'meta' => ['partial' => false]]),
        ]);
        $this->actingAs(User::factory()->create(), 'web')->postJson(self::URL, ['prompt' => 'More movies by this director', 'context_movie_id' => 550])
            ->assertOk()->assertJsonCount(1, 'data.movies')->assertJsonPath('data.movies.0.tmdb_id', 442);
        Http::assertSent(fn ($request) => str_ends_with($request->url(), '/recommendation-candidates')
            && $request['sources'] === [['kind' => 'director', 'id' => 83]] && $request['exclude_ids'] === [550]);
    }

    public function test_validated_generic_similarity_uses_page_context_even_if_the_model_needs_more_information(): void
    {
        config(['concierge.key' => 'fixture-key']);
        $intent = $this->intent(['mode' => 'unsupported', 'genres' => [], 'runtime_max' => null, 'year_from' => null]);
        Http::fake([
            'concierge.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode($intent)]]]]),
            'catalog.test/*/550' => Http::response($this->detail(550)),
            'catalog.test/*/550/experience' => Http::response($this->experience(550)),
        ]);
        $this->actingAs(User::factory()->create(), 'web')->postJson(self::URL, ['prompt' => 'Find something similar', 'context_movie_id' => 550])
            ->assertOk()->assertJsonPath('data.reference_movie.tmdb_id', 550)->assertJsonCount(1, 'data.movies');
        Http::assertSent(fn ($request) => str_contains($request->url(), 'concierge.test')
            && ! str_contains($request->body(), 'Verified 550') && ! isset($request['context_movie_id']));
    }

    public function test_exact_context_title_keeps_the_verified_summary_when_only_related_movies_are_needed(): void
    {
        config(['concierge.key' => 'fixture-key']);
        $intent = $this->intent(['mode' => 'context_similar', 'subject' => 'Verified 441',
            'runtime_max' => null, 'genres' => [], 'unwatched' => false]);
        Http::fake([
            'concierge.test/*' => Http::response(['choices' => [['message' => ['content' => json_encode($intent)]]]]),
            'catalog.test/*/search*' => Http::response($this->catalog()),
            'catalog.test/*/441/experience' => Http::response($this->experience(441)),
        ]);
        $this->actingAs(User::factory()->create(), 'web')->postJson(self::URL, [
            'prompt' => 'Find something similar to Verified 441',
            'context_movie_id' => 550,
        ])->assertOk()->assertJsonPath('data.reference_movie.tmdb_id', 441)
            ->assertJsonPath('data.reference_movie.title', 'Verified 441')
            ->assertJsonPath('data.movies.0.tmdb_id', 442);
        Http::assertSentCount(3);
    }

    public function test_explicit_year_disambiguates_duplicate_titles_without_using_the_current_movie(): void
    {
        $older = ['title' => 'Same Name', 'release_date' => '2010-01-01'] + $this->movie(441);
        $newer = ['title' => 'Same Name', 'release_date' => '2023-01-01'] + $this->movie(442);
        Http::fake([
            'catalog.test/*/search*' => Http::response(['data' => [$older, $newer], 'meta' => ['page' => 1, 'total_pages' => 1, 'total_results' => 2]]),
            'catalog.test/*/441/experience' => Http::response($this->experience(441)),
        ]);
        $this->actingAs(User::factory()->create(), 'web')->postJson(self::URL, ['prompt' => 'Find movies similar to Same Name (2010)', 'context_movie_id' => 550])
            ->assertOk()->assertJsonPath('data.reference_movie.tmdb_id', 441);
        Http::assertSentCount(2);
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

    public static function providers(): array
    {
        return [
            'OpenAI' => ['api.openai.com', '/v1/chat/completions', 'gpt-4.1-mini', false],
            'Groq' => ['api.groq.com', '/openai/v1/chat/completions', 'openai/gpt-oss-20b', true],
        ];
    }

    #[DataProvider('providers')]
    public function test_provider_interprets_and_catalog_supplies_all_verified_cards(string $host, string $path, string $model, bool $groq): void
    {
        $endpoint = 'https://'.$host.$path;
        config(['concierge.key' => 'fixture-key', 'concierge.endpoint' => $endpoint, 'concierge.model' => $model]);
        $user = User::factory()->create();
        Http::fake([$endpoint => Http::response(['choices' => [['message' => ['content' => json_encode($this->intent())]]]]),
            'catalog.test/*' => Http::response($this->catalog())]);
        $this->actingAs($user, 'web')->postJson(self::URL, ['context' => ['Recommend a comedy'], 'prompt' => 'Shorter and newer'])
            ->assertOk()->assertJsonPath('meta.interpreter', 'ai')->assertJsonPath('data.movies.0.title', 'Verified 441');
        Http::assertSent(function ($request) use ($endpoint, $model, $groq, $user) {
            if ($request->url() !== $endpoint) {
                return false;
            }
            $this->assertSame($model, $request['model']);
            $this->assertTrue($request['response_format']['json_schema']['strict']);
            $this->assertSame('Recommend a comedy', $request['messages'][1]['content']);
            $this->assertSame('Shorter and newer', $request['messages'][2]['content']);
            $this->assertStringNotContainsString($user->email, $request->body());
            $this->assertSame($groq ? 1024 : 500, $request['max_completion_tokens']);
            $payload = $request->data();
            if ($groq) {
                $this->assertArrayNotHasKey('store', $payload);
                $this->assertSame('low', $payload['reasoning_effort']);
                $this->assertFalse($payload['include_reasoning']);
            } else {
                $this->assertFalse($payload['store']);
                $this->assertArrayNotHasKey('reasoning_effort', $payload);
                $this->assertArrayNotHasKey('include_reasoning', $payload);
            }

            return true;
        });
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

    public function test_basic_warm_evening_is_a_movie_mood_without_a_weather_lookup(): void
    {
        Http::fake(['catalog.test/*' => Http::response($this->catalog())]);
        $this->actingAs(User::factory()->create(), 'web')->postJson(self::URL, ['prompt' => 'Suggest something to watch on a warm evening'])
            ->assertOk()->assertJsonPath('meta.interpreter', 'basic')->assertJsonCount(2, 'data.movies');
        Http::assertSent(fn ($request) => str_contains(urldecode($request->url()), 'genres[0]=35')
            && str_contains(urldecode($request->url()), 'genres[1]=10749'));
        Http::assertSentCount(1);
    }

    public function test_basic_current_weather_accepts_only_one_valid_location(): void
    {
        Http::fake([
            'api.open-meteo.com/v1/forecast*' => Http::response(['current' => ['weather_code' => 61, 'time' => '2026-11-26T12:15']]),
            'catalog.test/*' => Http::response($this->catalog()),
        ]);
        $prompt = ['prompt' => 'What should I watch based on the current weather?'];
        $location = ['device_location' => ['latitude' => 33.8938, 'longitude' => 35.5018]];
        $this->actingAs(User::factory()->create(), 'web');
        $this->postJson(self::URL, $prompt + $location + ['city_id' => 276781])->assertUnprocessable();
        $this->postJson(self::URL, $prompt + ['device_location' => ['latitude' => 0]])->assertUnprocessable();
        Http::assertNothingSent();
        $this->postJson(self::URL, $prompt + $location)->assertOk()->assertJsonPath('meta.interpreter', 'basic')
            ->assertJsonPath('data.movies.0.tmdb_id', 441);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/forecast')
            && (float) $request['latitude'] === 33.894 && (float) $request['longitude'] === 35.502);
        Http::assertSentCount(2);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class WeatherSuggestionsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        if (config('cache.default') === 'redis') {
            // Fixed city IDs must not reuse provider results from another test.
            config(['cache.prefix' => config('cache.prefix').':weather-test:'.bin2hex(random_bytes(8)).':']);
        }
        Http::preventStrayRequests();
    }

    private function city(): array
    {
        return ['id' => 276781, 'name' => 'Beirut', 'admin1' => 'Beirut', 'country' => 'Lebanon',
            'latitude' => 33.8938, 'longitude' => 35.5018];
    }

    private function summary(int $id, bool $poster = true): array
    {
        return ['tmdb_id' => $id, 'title' => 'Film '.$id, 'overview' => null, 'poster_path' => $poster ? '/poster.jpg' : null,
            'backdrop_path' => null, 'release_date' => '2024-01-01', 'tmdb_rating' => 7.0, 'tmdb_vote_count' => 500];
    }

    public function test_city_search_is_private_validated_bounded_and_hides_coordinates(): void
    {
        $url = '/api/v1/me/weather/cities?query=Beirut';
        $this->getJson($url)->assertUnauthorized();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->getJson($url)->assertForbidden();
        $user->forceFill(['email_verified_at' => now()])->save();
        Http::fake(['geocoding-api.open-meteo.com/v1/search*' => Http::response(['results' => [$this->city()]])]);
        $first = $this->actingAs($user)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.0.name', 'Beirut');
        $this->assertArrayNotHasKey('latitude', $first->json('data.0'));
        $this->assertArrayNotHasKey('longitude', $first->json('data.0'));
        $this->getJson($url)->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['count'] === 5 && $request['name'] === 'Beirut');
        $user->forceFill(['account_status' => 'banned'])->save();
        $this->actingAs($user)->getJson($url)->assertForbidden();
    }

    public static function invalidInputs(): array
    {
        return [['cities?query=a'], ['cities?query[]=Beirut'], ['cities?query=https://example.com'],
            ['suggestions'], ['suggestions?city_id=-1'], ['suggestions?city_id[]=1'], ['suggestions?city_id=1.2']];
    }

    #[DataProvider('invalidInputs')]
    public function test_invalid_input_stops_before_provider(string $path): void
    {
        Http::fake();
        $this->actingAs(User::factory()->create())->getJson('/api/v1/me/weather/'.$path)->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_device_weather_requires_a_verified_session_and_uses_only_rounded_location(): void
    {
        $url = '/api/v1/me/weather/suggestions';
        $coordinates = ['latitude' => 33.89383, 'longitude' => 35.50182];
        Http::fake([
            'api.open-meteo.com/v1/forecast*' => Http::response(['current' => ['weather_code' => 61, 'time' => '2026-11-26T12:15']]),
            'catalog.test/api/internal/v1/movies/discover*' => Http::response(['data' => [$this->summary(3)], 'meta' => ['page' => 1, 'total_pages' => 1, 'total_results' => 1]]),
        ]);
        $this->postJson($url, $coordinates)->assertUnauthorized();
        $this->actingAs(User::factory()->unverified()->create())->postJson($url, $coordinates)->assertForbidden();
        $this->actingAs(User::factory()->create());
        $this->postJson($url, ['latitude' => 91, 'longitude' => 0])->assertUnprocessable();
        $this->postJson($url.'?longitude=0', ['latitude' => 0])->assertUnprocessable();
        $this->postJson($url, $coordinates + ['city_id' => 276781])->assertUnprocessable();
        Http::assertNothingSent();
        $response = $this->postJson($url, $coordinates)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.city.id', null)->assertJsonPath('data.city.label', 'Approximate device location')
            ->assertJsonPath('data.movies.0.tmdb_id', 3);
        $this->assertArrayNotHasKey('latitude', $response->json('data.city'));
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/forecast')
            && (float) $request['latitude'] === 33.894 && (float) $request['longitude'] === 35.502);
        Http::assertSentCount(2);
    }

    public function test_selecting_a_city_reuses_the_validated_search_coordinates(): void
    {
        Http::fake([
            'geocoding-api.open-meteo.com/v1/search*' => Http::response(['results' => [$this->city()]]),
            'api.open-meteo.com/v1/forecast*' => Http::response(['current' => ['weather_code' => 61, 'time' => '2026-11-26T12:15']]),
            'catalog.test/api/internal/v1/movies/discover*' => Http::response(['data' => [$this->summary(3)], 'meta' => ['page' => 1, 'total_pages' => 1, 'total_results' => 1]]),
        ]);
        $this->actingAs(User::factory()->create())->getJson('/api/v1/me/weather/cities?query=Beirut')->assertOk();
        $this->getJson('/api/v1/me/weather/suggestions?city_id=276781')->assertOk()
            ->assertJsonPath('data.city.id', 276781)->assertJsonPath('data.movies.0.tmdb_id', 3);
        Http::assertSentCount(3);
    }

    public function test_weather_candidates_filter_current_owner_exclusions_and_do_not_leak_private_data(): void
    {
        $user = User::factory()->create();
        $user->watchlistEntries()->create(['tmdb_id' => 1]);
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/v1/get')) {
                return Http::response($this->city());
            }
            if (str_contains($request->url(), '/v1/forecast')) {
                return Http::response(['current' => ['weather_code' => 61, 'time' => '2026-11-26T12:15']]);
            }
            if (str_contains($request->url(), '/movies/discover')) {
                return Http::response(['data' => [$this->summary(1), $this->summary(2, false), $this->summary(3)],
                    'meta' => ['page' => 1, 'total_pages' => 1, 'total_results' => 3]]);
            }

            return Http::response([], 500);
        });
        $url = '/api/v1/me/weather/suggestions?city_id=276781';
        $response = $this->actingAs($user)->getJson($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('data.weather.condition', 'Rain')->assertJsonPath('data.movies.0.tmdb_id', 3)
            ->assertJsonCount(1, 'data.movies');
        $this->assertStringNotContainsString('latitude', $response->getContent());
        $this->assertStringNotContainsString('watchlist', $response->getContent());
        $this->assertStringNotContainsString('test-only', $response->getContent());
        Http::assertSent(fn ($request) => str_contains($request->url(), '/movies/discover')
            && $request->data() === ['category' => 'popular', 'page' => 1, 'sort' => 'popularity.desc', 'genres' => [18, 10749], 'genre_match' => 'any']
            && $request->hasHeader('X-VYBE-Service-Token', 'test-only') && ! isset($request['user_id']));
        $other = User::factory()->create();
        $this->actingAs($other)->getJson($url)->assertOk()->assertJsonPath('data.movies.0.tmdb_id', 1);
        $user->watchedMovies()->create(['tmdb_id' => 3, 'watched_at' => now()]);
        $this->actingAs($user)->getJson($url)->assertOk()->assertJsonCount(0, 'data.movies');
        Http::assertSentCount(5); // One city, one weather, and one Catalog page per owner request.
    }

    public function test_missing_city_and_provider_failure_are_safe(): void
    {
        $user = User::factory()->create();
        Http::fake(['geocoding-api.open-meteo.com/v1/get*' => Http::response([], 404)]);
        $this->actingAs($user)->getJson('/api/v1/me/weather/suggestions?city_id=276781')->assertNotFound()
            ->assertJsonPath('code', 'CITY_NOT_FOUND');
        Http::fake(['geocoding-api.open-meteo.com/v1/search*' => Http::response(['secret' => 'never-public'], 429)]);
        $this->getJson('/api/v1/me/weather/cities?query=Paris')->assertStatus(503)
            ->assertExactJson(['message' => 'Weather is temporarily unavailable.', 'code' => 'WEATHER_UNAVAILABLE']);
    }

    public function test_weather_failure_and_catalog_failure_are_independent(): void
    {
        $user = User::factory()->create();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/v1/get')) {
                return Http::response($this->city());
            }
            if (str_contains($request->url(), '/v1/forecast')) {
                return Http::response(['current' => ['weather_code' => 'bad', 'time' => 'bad']]);
            }

            return Http::response([], 503);
        });
        $this->actingAs($user)->getJson('/api/v1/me/weather/suggestions?city_id=276781')->assertStatus(503)
            ->assertJsonPath('code', 'WEATHER_UNAVAILABLE');
        Http::assertSentCount(2);
    }

    public function test_catalog_failure_preserves_safe_error_and_does_not_change_for_you(): void
    {
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/v1/get')) {
                return Http::response($this->city());
            }
            if (str_contains($request->url(), '/v1/forecast')) {
                return Http::response(['current' => ['weather_code' => 0, 'time' => '2026-11-26T12:15']]);
            }

            return Http::response(['secret' => 'never-public'], 503);
        });
        $response = $this->actingAs(User::factory()->create())
            ->getJson('/api/v1/me/weather/suggestions?city_id=276781')->assertStatus(503)
            ->assertJsonPath('code', 'UPSTREAM_UNAVAILABLE');
        $this->assertStringNotContainsString('never-public', $response->getContent());
        Http::assertSentCount(3);
    }
}

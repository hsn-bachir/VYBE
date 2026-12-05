<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class NearbyCinemasTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['geoapify.key' => 'test-only']);
        Http::preventStrayRequests();
    }

    private function city(): array
    {
        return ['id' => 276781, 'name' => 'Beirut', 'country' => 'Lebanon',
            'latitude' => 33.8938, 'longitude' => 35.5018];
    }

    private function feature(string $id, string $name, float $lon = 35.502, float $lat = 33.894): array
    {
        return ['type' => 'Feature', 'properties' => ['place_id' => $id, 'name' => $name,
            'formatted' => 'Beirut, Lebanon'], 'geometry' => ['coordinates' => [$lon, $lat]]];
    }

    private function fake(array $features): void
    {
        Http::fake(function ($request) use ($features) {
            if (str_contains($request->url(), 'geocoding-api.open-meteo.com/v1/get')) {
                return Http::response($this->city());
            }
            if (str_contains($request->url(), 'api.geoapify.com/v2/places')) {
                return Http::response(['features' => $features]);
            }
            if (str_contains($request->url(), 'maps.geoapify.com/v1/staticmap')) {
                return Http::response("\x89PNG\r\n\x1a\nfixture", 200, ['Content-Type' => 'image/png']);
            }

            return Http::response([], 500);
        });
    }

    public function test_access_validation_and_privacy_before_provider_calls(): void
    {
        $url = '/api/v1/me/cinemas?city_id=276781';
        $this->getJson($url)->assertUnauthorized();
        $this->get('/api/v1/me/cinemas/map?city_id=276781')->assertUnauthorized();
        $user = User::factory()->unverified()->create();
        $this->actingAs($user)->getJson($url)->assertForbidden();
        $user->forceFill(['email_verified_at' => now()])->save();
        Http::fake();
        foreach (['', '?city_id=-1', '?city_id[]=1', '?city_id=1.5', '?city_id=9999999999', '?latitude=33'] as $query) {
            $this->actingAs($user)->getJson('/api/v1/me/cinemas'.$query)->assertUnprocessable();
        }
        $this->getJson('/api/v1/me/cinemas/map?city_id[]=1')->assertUnprocessable();
        Http::assertNothingSent();
        $user->forceFill(['account_status' => 'banned'])->save();
        $this->actingAs($user)->getJson($url)->assertForbidden();
    }

    public function test_device_list_and_map_use_the_rounded_origin_without_geocoding(): void
    {
        $this->fake([$this->feature('a', 'Cinema A')]);
        $device = ['latitude' => 33.8938, 'longitude' => 35.5018];
        $this->actingAs(User::factory()->create())->postJson('/api/v1/me/cinemas', $device)
            ->assertOk()->assertHeader('Cache-Control', 'no-store, private')->assertJsonPath('data.city.id', null)
            ->assertJsonPath('data.cinemas.0.distance_m', 0);
        $this->postJson('/api/v1/me/cinemas/map', $device)->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->postJson('/api/v1/me/cinemas/map', ['latitude' => 0, 'longitude' => -181])->assertUnprocessable();
        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'geocoding-api.open-meteo.com'));
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.geoapify.com/v2/places')
            && $request['filter'] === 'circle:35.502,33.894,12000');
        Http::assertSentCount(3);
    }

    public function test_filters_invalid_duplicate_and_distant_venues_and_caches_shared_results(): void
    {
        $features = [$this->feature('a', 'Cinema A'), $this->feature('a', 'Cinema A duplicate'),
            $this->feature('alias', 'Cinema A'),
            $this->feature('b', 'Cinema B'), $this->feature('far', 'Distant', 36.0, 34.0),
            ['properties' => ['name' => 'No coordinates']], ['geometry' => ['coordinates' => [35.5, 33.89]]]];
        $this->fake($features);
        $url = '/api/v1/me/cinemas?city_id=276781';
        $first = $this->actingAs(User::factory()->create())->getJson($url)->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')->assertJsonCount(2, 'data.cinemas')
            ->assertJsonPath('data.cinemas.0.name', 'Cinema A')->assertJsonPath('meta.radius_m', 12000);
        $this->assertArrayNotHasKey('latitude', $first->json('data.city'));
        $this->assertStringNotContainsString('test-only', $first->getContent());
        $this->assertStringContainsString('OpenStreetMap', $first->json('meta.attribution'));
        $this->actingAs(User::factory()->create())->getJson($url)->assertOk();
        Http::assertSentCount(2);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'api.geoapify.com/v2/places')
            && $request['categories'] === 'entertainment.cinema' && $request['limit'] === 20
            && str_contains($request['filter'], ',12000') && $request->hasHeader('X-Api-Key', 'test-only'));
    }

    public function test_rejects_invalid_provider_coordinates_before_returning_venues(): void
    {
        $this->fake([$this->feature('bad-lon', 'Invalid longitude', 181, 33.9),
            $this->feature('bad-lat', 'Invalid latitude', 35.5, 91),
            $this->feature('valid', 'Valid cinema')]);
        $this->actingAs(User::factory()->create())->getJson('/api/v1/me/cinemas?city_id=276781')
            ->assertOk()->assertJsonCount(1, 'data.cinemas')
            ->assertJsonPath('data.cinemas.0.name', 'Valid cinema');
    }

    public function test_map_is_bounded_cached_and_never_exposes_key(): void
    {
        $this->fake([$this->feature('a', 'Cinema A')]);
        $user = User::factory()->create();
        $url = '/api/v1/me/cinemas/map?city_id=276781';
        $first = $this->actingAs($user)->get($url)->assertOk()->assertHeader('Content-Type', 'image/png')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertStringStartsWith("\x89PNG", $first->getContent());
        $this->get($url)->assertOk();
        Http::assertSentCount(3);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'maps.geoapify.com/v1/staticmap')
            && $request['width'] === 800 && $request['height'] === 480
            && count($request['markers']) === 1 && $request['markers'][0]['lat'] === 33.894);
    }

    public function test_invalid_city_is_safe(): void
    {
        $user = User::factory()->create();
        Http::fake(['geocoding-api.open-meteo.com/v1/get*' => Http::response([], 404)]);
        $this->actingAs($user)->getJson('/api/v1/me/cinemas?city_id=276781')->assertNotFound()
            ->assertJsonPath('code', 'CITY_NOT_FOUND');
    }

    public function test_empty_results_do_not_request_a_map(): void
    {
        $this->fake([]);
        $this->actingAs(User::factory()->create())->getJson('/api/v1/me/cinemas?city_id=276781')
            ->assertOk()->assertJsonCount(0, 'data.cinemas');
        $this->get('/api/v1/me/cinemas/map?city_id=276781')->assertNotFound()->assertJsonPath('code', 'NO_CINEMAS');
        Http::assertSentCount(2);
    }

    public function test_provider_rate_limit_is_safe(): void
    {
        Http::fake(['geocoding-api.open-meteo.com/v1/get*' => Http::response($this->city()),
            'api.geoapify.com/v2/places*' => Http::response(['secret' => 'never-public'], 429)]);
        $this->actingAs(User::factory()->create())->getJson('/api/v1/me/cinemas?city_id=276781')->assertStatus(429)
            ->assertExactJson(['message' => 'Cinema search is temporarily rate limited. Try again later.', 'code' => 'PLACES_RATE_LIMITED']);
    }

    public function test_malformed_places_or_map_image_returns_safe_unavailable(): void
    {
        $user = User::factory()->create();
        Http::fake(['geocoding-api.open-meteo.com/v1/get*' => Http::response($this->city()),
            'api.geoapify.com/v2/places*' => Http::response(['features' => 'bad'])]);
        $this->actingAs($user)->getJson('/api/v1/me/cinemas?city_id=276781')->assertStatus(503)
            ->assertJsonPath('code', 'PLACES_UNAVAILABLE');
        $this->fake([$this->feature('a', 'Cinema A')]);
        Http::fake(['maps.geoapify.com/v1/staticmap*' => Http::response('secret-error', 500)]);
        $response = $this->get('/api/v1/me/cinemas/map?city_id=276781')->assertStatus(503)
            ->assertJsonPath('code', 'PLACES_UNAVAILABLE');
        $this->assertStringNotContainsString('secret-error', $response->getContent());
    }
}

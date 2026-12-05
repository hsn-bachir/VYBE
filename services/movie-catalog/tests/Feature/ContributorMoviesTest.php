<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ContributorMoviesTest extends TestCase
{
    use RefreshDatabase;

    public function test_director_results_use_exact_person_and_director_credits(): void
    {
        config(['catalog.internal_token' => 'fixture-token', 'catalog.tmdb_token' => 'fixture-provider']);
        Http::preventStrayRequests();
        Http::fake([
            'api.themoviedb.org/3/search/person*' => Http::response(['results' => [
                ['id' => 41, 'name' => 'Fixture Director', 'known_for_department' => 'Directing', 'popularity' => 50],
                ['id' => 23, 'name' => 'Fixture Director', 'known_for_department' => 'Directing', 'popularity' => 2],
                ['id' => 71, 'name' => 'Different Person'],
            ]]),
            'api.themoviedb.org/3/person/41/movie_credits*' => Http::response(['crew' => [
                ['id' => 101, 'title' => 'Directed', 'job' => 'Director', 'popularity' => 10],
                ['id' => 102, 'title' => 'Only Produced', 'job' => 'Producer', 'popularity' => 40],
                ['id' => 103, 'title' => 'Excluded Adult', 'job' => 'Director', 'adult' => true],
            ]]),
        ]);
        $path = '/api/internal/v1/movies/contributor?name=Fixture+Director&role=director';
        $this->getJson($path)->assertForbidden();
        Http::assertNothingSent();
        $this->withHeader('X-VYBE-Service-Token', 'fixture-token')->getJson($path)
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.tmdb_id', 101);
        $this->getJson($path)->assertOk();
        Http::assertSentCount(2);
        $this->assertDatabaseHas('movies', ['tmdb_id' => 101, 'title' => 'Directed']);
        $this->assertDatabaseMissing('movies', ['tmdb_id' => 102]);
    }
}

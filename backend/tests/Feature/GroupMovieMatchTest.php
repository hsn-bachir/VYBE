<?php

namespace Tests\Feature;

use App\Enums\MovieNightRsvp;
use App\Models\MovieNight;
use App\Models\MovieNightInvitation;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GroupMovieMatchTest extends TestCase
{
    use RefreshDatabase;

    private User $host;

    private MovieNight $night;

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        Http::preventStrayRequests();
        $this->host = User::factory()->create();
        $this->night = new MovieNight(['title' => 'Test screening', 'starts_at' => now()->addDay(), 'timezone' => 'Asia/Beirut']);
        $this->night->host()->associate($this->host);
        $this->night->save();
    }

    private function base(): string
    {
        return '/api/v1/me/movie-nights/'.$this->night->id;
    }

    private function signIn(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function guest(MovieNightRsvp $status): User
    {
        $user = User::factory()->create();
        $invitation = new MovieNightInvitation(['rsvp_status' => $status]);
        $invitation->movieNight()->associate($this->night);
        $invitation->invitedUser()->associate($user);
        $invitation->save();

        return $user;
    }

    private function feature(int $id, int $genre = 53, float $rating = 8): array
    {
        return ['movie' => ['tmdb_id' => $id, 'title' => 'Verified '.$id, 'overview' => null,
            'poster_path' => '/poster.jpg', 'backdrop_path' => null, 'release_date' => null,
            'tmdb_rating' => $rating, 'tmdb_vote_count' => 5000],
            'genres' => [['id' => $genre, 'name' => 'Genre']], 'actors' => [], 'writers' => [], 'directors' => [], 'sources' => []];
    }

    private function fakeCatalog(): void
    {
        Http::fake(function ($request) {
            $this->assertTrue($request->hasHeader('X-VYBE-Service-Token', 'test-only'));
            if (str_ends_with($request->url(), '/recommendation-candidates')) {
                if (isset($request['reference_ids'])) {
                    $this->assertSame(['reference_ids'], array_keys($request->data()));
                    $ids = array_reverse($request['reference_ids']);
                    $features = array_map(fn ($id) => $id === 300 ? $this->feature(300, 35, 9) : $this->feature($id), $ids);
                } else {
                    $this->assertSame(['sources' => [['kind' => 'genre', 'id' => 53]]], $request->data());
                    $features = [$this->feature(300, 35, 9), $this->feature(200), $this->feature(100), $this->feature(100)];
                }

                return Http::response(['data' => $features, 'meta' => ['partial' => false]]);
            }
            if (str_contains($request->url(), '/popular')) {
                return Http::response(['data' => [$this->feature(900)['movie']],
                    'meta' => ['page' => 1, 'total_pages' => 1, 'total_results' => 1]]);
            }

            return Http::response(['data' => $this->feature(100)['movie'] + [
                'original_title' => null, 'runtime' => 120, 'original_language' => 'en', 'genres' => [],
            ], 'meta' => ['stale' => false]]);
        });
    }

    public function test_only_active_accepted_members_can_generate_and_consent_is_private_and_off_by_default(): void
    {
        $this->fakeCatalog();
        $base = $this->base();
        $this->getJson($base.'/recommendations')->assertUnauthorized();
        foreach ([User::factory()->create(), $this->guest(MovieNightRsvp::Pending), $this->guest(MovieNightRsvp::Declined)] as $outsider) {
            $this->signIn($outsider);
            $this->getJson($base.'/recommendations')->assertNotFound();
            $this->putJson($base.'/match-consent', ['enabled' => true])->assertNotFound();
        }
        $guest = $this->guest(MovieNightRsvp::Accepted);
        $this->signIn($guest);
        $this->getJson($base.'/match-consent')->assertExactJson(['data' => ['enabled' => false]]);
        $this->putJson($base.'/match-consent', ['enabled' => true, 'user_id' => $this->host->id])->assertUnprocessable();
        $this->putJson($base.'/match-consent', ['enabled' => true])->assertOk()->assertJsonPath('data.enabled', true);
        $this->getJson($base.'/recommendations')->assertOk()->assertJsonPath('meta.mode', 'general');
        $this->signIn($this->host);
        $this->getJson($base.'/match-consent')->assertExactJson(['data' => ['enabled' => false]]);
        $this->getJson($base.'/recommendations')->assertOk()->assertJsonPath('data.0.tmdb_id', 900);
        $guest->forceFill(['account_status' => User::STATUS_RESTRICTED])->save();
        $this->signIn($guest);
        $this->getJson($base.'/recommendations')->assertForbidden();
        $this->putJson($base.'/match-consent', ['enabled' => false])->assertOk()->assertJsonPath('data.enabled', false);
    }

    public function test_shared_genres_rank_once_and_withdrawal_cannot_publish_a_new_private_slate(): void
    {
        $this->fakeCatalog();
        $base = $this->base();
        $guest = $this->guest(MovieNightRsvp::Accepted);
        $third = $this->guest(MovieNightRsvp::Accepted);
        $noHistory = $this->guest(MovieNightRsvp::Accepted);
        $privateFourth = $this->guest(MovieNightRsvp::Accepted);
        foreach ([$this->host, $guest, $third, $privateFourth] as $i => $user) {
            $user->movieRatings()->createMany([['tmdb_id' => 50 + $i * 2, 'rating' => 5], ['tmdb_id' => 51 + $i * 2, 'rating' => 4]]);
        }
        foreach ([$this->host, $guest, $third, $noHistory] as $user) {
            $this->signIn($user);
            $this->putJson($base.'/match-consent', ['enabled' => true])->assertOk();
        }
        $this->signIn($this->host);
        $first = $this->getJson($base.'/recommendations')->assertOk()->assertJsonPath('meta.mode', 'group')
            ->assertJsonPath('data.0.tmdb_id', 100)->assertJsonCount(3, 'data')->json();
        Http::assertSent(fn ($request) => ($request['reference_ids'] ?? []) === [50, 51, 52, 53, 54, 55]);
        $this->signIn($guest);
        $this->getJson($base.'/recommendations')->assertExactJson($first);
        $catalogRequests = count(Http::recorded());
        $this->getJson($base.'/recommendations')->assertExactJson($first);
        Http::assertSentCount($catalogRequests);
        $this->signIn($this->host);
        $this->postJson($base.'/movies', ['tmdb_id' => 100])->assertCreated();
        $this->getJson($base.'/recommendations')->assertOk()->assertJsonPath('data.0.tmdb_id', 200)->assertJsonCount(2, 'data');
        $this->signIn($third);
        $this->putJson($base.'/match-consent', ['enabled' => false])->assertOk();
        $this->putJson($base.'/match-consent', ['enabled' => true])->assertOk();
        $this->getJson($base.'/recommendations')->assertJsonPath('meta.mode', 'general');
        $this->putJson($base.'/rsvp', ['rsvp_status' => 'declined'])->assertOk();
        $this->getJson($base.'/recommendations')->assertNotFound();
        $this->putJson($base.'/rsvp', ['rsvp_status' => 'accepted'])->assertOk();
        $this->getJson($base.'/match-consent')->assertExactJson(['data' => ['enabled' => false]]);
    }

    public function test_generating_is_rate_limited_and_closed_events_reject_it(): void
    {
        $this->signIn($this->host);
        $base = $this->base();
        Http::fake(['*' => Http::response([], 503)]);
        $this->getJson($base.'/recommendations')->assertServiceUnavailable();
        $this->night->forceFill(['status' => 'finalized', 'finalized_at' => now(), 'finalized_tmdb_id' => 100])->save();
        $this->getJson($base.'/recommendations')->assertConflict();
        $this->night->forceFill(['status' => 'cancelled', 'cancelled_at' => now(), 'finalized_at' => null, 'finalized_tmdb_id' => null])->save();
        $this->getJson($base.'/recommendations')->assertConflict();
        $this->night->forceFill(['status' => 'scheduled', 'cancelled_at' => null, 'starts_at' => now()->subMinute()])->save();
        for ($i = 0; $i < 3; $i++) {
            $this->getJson($base.'/recommendations')->assertConflict();
        }
        $this->getJson($base.'/recommendations')->assertTooManyRequests();
        Http::assertSentCount(1);
    }
}

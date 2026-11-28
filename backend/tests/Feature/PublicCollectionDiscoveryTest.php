<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\User;
use App\Services\CollectionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicCollectionDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/collections';

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        Http::preventStrayRequests();
    }

    private function collection(User $user, array $values = []): Collection
    {
        return $user->collections()->create($values + ['name' => 'Shared films', 'description' => null, 'visibility' => 'public']);
    }

    private function catalog(): void
    {
        Http::fake(function ($request) {
            $ids = $request['tmdb_ids'];

            return Http::response(['data' => array_map(fn ($id) => ['tmdb_id' => $id, 'title' => 'Fixture '.$id,
                'poster_path' => null, 'backdrop_path' => null, 'overview' => null, 'release_date' => null,
                'tmdb_rating' => null, 'tmdb_vote_count' => null], $ids),
                'meta' => ['requested_count' => count($ids), 'returned_count' => count($ids), 'missing_tmdb_ids' => []]]);
        });
    }

    public function test_guest_and_member_discover_existing_eligible_public_collections_with_exact_safe_projection(): void
    {
        $active = User::factory()->create(['bio' => 'Private bio', 'firebase_uid' => 'private-fixture']);
        $restricted = User::factory()->create(['account_status' => 'restricted']);
        $older = $this->collection($active, ['created_at' => '2020-01-01 00:00:00']);
        $newer = $this->collection($restricted);
        $expected = ['data' => array_map(fn ($c) => ['id' => $c->id, 'name' => $c->name, 'description' => null,
            'movie_count' => 0, 'creator' => ['id' => $c->user->id, 'username' => $c->user->username, 'avatar_url' => null], 'preview_movies' => []], [$newer, $older]),
            'meta' => ['page' => 1, 'per_page' => 20, 'total_pages' => 1, 'total_results' => 2, 'preview_metadata_unavailable' => false]];
        $this->get(self::URL)->assertOk()->assertHeader('Content-Type', 'application/json')
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson($expected);
        $this->actingAs(User::factory()->create(), 'web')->get(self::URL)->assertOk()->assertExactJson($expected);
        Http::assertNothingSent();
    }

    public function test_privacy_and_owner_eligibility_apply_before_counts_and_previews(): void
    {
        $user = User::factory()->create();
        $public = $this->collection($user);
        $this->collection($user, ['visibility' => 'private'])->movies()->create(['tmdb_id' => 90000]);
        $user->collections()->where('system_key', 'favorites')->update(['visibility' => 'public']);
        $this->collection($user, ['system_key' => 'internal'])->movies()->create(['tmdb_id' => 90001]);
        foreach ([['account_status' => 'banned'], ['account_status' => 'deactivated'], ['email_verified_at' => null], ['invitation_pending' => true]] as $attributes) {
            $this->collection(User::factory()->create($attributes))->movies()->create(['tmdb_id' => 90002]);
        }
        $this->get(self::URL)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $public->id)
            ->assertJsonPath('meta.total_results', 1)->assertJsonPath('data.0.preview_movies', []);
        Http::assertNothingSent();
    }

    public function test_creation_order_ties_pagination_and_empty_out_of_range_pages(): void
    {
        $user = User::factory()->create();
        $first = $this->collection($user, ['created_at' => '2020-01-01 00:00:00']);
        $second = $this->collection($user, ['created_at' => '2021-01-01 00:00:00']);
        $third = $this->collection($user, ['created_at' => '2021-01-01 00:00:00']);
        $this->get(self::URL.'?per_page=2')->assertJsonPath('data.0.id', $third->id)->assertJsonPath('data.1.id', $second->id)
            ->assertJsonPath('meta.total_results', 3)->assertJsonPath('meta.total_pages', 2);
        $this->get(self::URL.'?per_page=2&page=2')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $first->id);
        $this->get(self::URL.'?page=10000')->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 3);
        $user->collections()->whereNull('system_key')->update(['visibility' => 'private']);
        $this->get(self::URL)->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 0)->assertJsonPath('meta.total_pages', 0);
        Http::assertNothingSent();
    }

    public static function invalidParameters(): array
    {
        return array_map(fn ($query) => [$query], ['page=0', 'page=10001', 'page[]=1', 'per_page=0', 'per_page=51',
            'per_page[]=1', 'id=1', 'user_id=1', 'visibility=private', 'search=film', 'sort=popular', 'include_previews=0']);
    }

    #[DataProvider('invalidParameters')]
    public function test_rejects_invalid_and_unsupported_inputs(string $query): void
    {
        $this->get(self::URL.'?'.$query)->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
        Http::assertNothingSent();
    }

    public function test_rejects_all_request_bodies_instead_of_using_body_pagination(): void
    {
        foreach (['{}', '[]', '{"page":2}'] as $body) {
            $this->call('GET', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
                ->assertUnprocessable()->assertJsonValidationErrors('body')->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->get(self::URL.'/01')->assertUnprocessable()->assertJsonValidationErrors('id');
        Http::assertNothingSent();
    }

    public function test_fifty_rows_use_three_bounded_batches_and_constant_domain_query_count(): void
    {
        $user = User::factory()->create();
        for ($i = 1; $i <= 50; $i++) {
            $c = $this->collection($user);
            for ($j = 1; $j <= 4; $j++) {
                $c->movies()->create(['tmdb_id' => $i * 10 + $j]);
            }
        }
        $this->catalog();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get(self::URL.'?per_page=50')->assertOk()->assertJsonCount(50, 'data')->assertJsonCount(3, 'data.0.preview_movies')
            ->assertJsonPath('data.0.movie_count', 4)->assertJsonPath('meta.total_results', 50);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(8, $queries); // Four candidate reads plus fresh rows/creator/previews/count after Catalog.
        Http::assertSentCount(3);
        $ids = [];
        foreach (Http::recorded() as [$request]) {
            $this->assertLessThanOrEqual(50, count($request['tmdb_ids']));
            $ids = array_merge($ids, $request['tmdb_ids']);
        }
        $this->assertCount(150, array_unique($ids));
        $this->assertSame([], array_values(array_filter($ids, fn ($id) => $id % 10 === 1)));
    }

    public function test_preview_ids_are_deduplicated_and_catalog_outages_preserve_collections(): void
    {
        $user = User::factory()->create();
        foreach (range(1, 3) as $unused) {
            $this->collection($user)->movies()->create(['tmdb_id' => 550]);
        }
        $this->catalog();
        $this->get(self::URL)->assertOk()->assertJsonPath('data.0.preview_movies.0.tmdb_id', 550);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request['tmdb_ids'] === [550]);
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake(['*' => Http::response([], 503)]);
        $this->get(self::URL)->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('meta.total_results', 3)
            ->assertJsonPath('meta.preview_metadata_unavailable', true)->assertJsonPath('data.0.preview_movies.0.title', null);
    }

    public function test_publication_withdrawal_and_owner_status_changes_recheck_each_request(): void
    {
        $user = User::factory()->create();
        $c = $this->collection($user, ['visibility' => 'private']);
        $this->actingAs($user, 'web');
        $this->get(self::URL)->assertJsonPath('meta.total_results', 0);
        $this->patchJson('/api/v1/me/collections/'.$c->id, ['visibility' => 'public'])->assertOk();
        $this->get(self::URL)->assertJsonPath('meta.total_results', 1);
        $this->patchJson('/api/v1/me/collections/'.$c->id, ['visibility' => 'private'])->assertOk();
        $this->get(self::URL)->assertJsonPath('meta.total_results', 0);
        $this->assertDatabaseHas('collections', ['id' => $c->id, 'visibility' => 'private']);
        $c->update(['visibility' => 'public']);
        $user->forceFill(['email_verified_at' => null])->save();
        $this->get(self::URL)->assertOk()->assertJsonPath('meta.total_results', 0);
        Http::assertNothingSent();
    }

    public function test_discovery_shares_the_public_read_throttle(): void
    {
        for ($i = 0; $i < 119; $i++) {
            $this->get('/api/v1/users/2147483647')->assertNotFound();
        }
        $this->get(self::URL)->assertOk();
        $this->get(self::URL)->assertTooManyRequests()->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Too many requests.']);
    }

    public function test_unexpected_failure_is_sanitized_without_accept_header(): void
    {
        $this->mock(CollectionService::class)->shouldReceive('discoverPublic')->andThrow(new \RuntimeException('Internal diagnostic'));
        $this->get(self::URL)->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
    }
}

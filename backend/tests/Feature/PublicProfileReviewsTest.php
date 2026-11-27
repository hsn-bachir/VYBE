<?php

namespace Tests\Feature;

use App\Models\Review;
use App\Models\User;
use App\Services\ReviewService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicProfileReviewsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        Http::preventStrayRequests();
    }

    private function review(User $owner, int $movie = 1, array $values = []): Review
    {
        $review = $owner->reviews()->create(['tmdb_id' => $movie, 'body' => 'Public fixture', 'contains_spoilers' => false]);
        $review->forceFill($values)->save();

        return $review;
    }

    private function url(User $subject, string $query = ''): string
    {
        return '/api/v1/users/'.$subject->id.'/reviews'.$query;
    }

    private function catalog(?callable $during = null, bool $missing = false): void
    {
        $level = DB::transactionLevel();
        Http::fake(function ($request) use ($during, $missing, $level) {
            $this->assertSame($level, DB::transactionLevel());
            if ($during) {
                $during();
            }
            $ids = $request['tmdb_ids'];
            $this->assertSame(['tmdb_ids'], array_keys($request->data()));
            $this->assertLessThanOrEqual(50, count($ids));
            $this->assertSame($ids, array_values(array_unique($ids)));

            return Http::response(['data' => $missing ? [] : array_map(fn ($id) => ['tmdb_id' => $id, 'title' => 'Fixture '.$id,
                'poster_path' => null, 'backdrop_path' => null, 'overview' => null, 'release_date' => null,
                'tmdb_rating' => null, 'tmdb_vote_count' => null], $ids),
                'meta' => ['requested_count' => count($ids), 'returned_count' => $missing ? 0 : count($ids), 'missing_tmdb_ids' => $missing ? $ids : []]]);
        });
    }

    public function test_guest_and_non_follower_receive_exact_safe_projection_even_for_owner(): void
    {
        $owner = User::factory()->create();
        $review = $this->review($owner, 7, ['moderator_spoiler' => true]);
        $this->catalog();
        $first = $this->get($this->url($owner))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $data = $first->json('data.0');
        $this->assertSame(['id', 'tmdb_id', 'author', 'body', 'contains_spoilers', 'created_at', 'updated_at', 'movie', 'metadata_status'], array_keys($data));
        $this->assertSame((string) $review->id, $data['id']);
        $this->assertSame(['id' => $owner->id, 'username' => $owner->username, 'avatar_url' => null], $data['author']);
        $this->assertTrue($data['contains_spoilers']);
        $this->assertSame('Fixture 7', $data['movie']['title']);
        foreach ([User::factory()->create(), $owner, User::factory()->create(['role' => 'admin'])] as $viewer) {
            $this->actingAs($viewer, 'web')->get($this->url($owner))->assertOk()->assertExactJson($first->json());
        }
    }

    public static function eligibility(): array
    {
        return [['active', true, false, 200], ['restricted', true, false, 200], ['banned', true, false, 404], ['deactivated', true, false, 404],
            ['active', false, false, 404], ['active', true, true, 404]];
    }

    #[DataProvider('eligibility')]
    public function test_subject_eligibility(string $status, bool $verified, bool $pending, int $expected): void
    {
        $owner = User::factory()->create(['account_status' => $status, 'email_verified_at' => $verified ? now() : null, 'invitation_pending' => $pending]);
        $response = $this->get($this->url($owner))->assertStatus($expected)->assertHeader('Cache-Control', 'no-store, private');
        if ($expected === 404) {
            $response->assertExactJson(['message' => 'Not found.']);
        } else {
            $response->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 0);
        }
        Http::assertNothingSent();
    }

    public function test_missing_subject_is_indistinguishable(): void
    {
        $this->get('/api/v1/users/2147483647/reviews')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        Http::assertNothingSent();
    }

    public function test_filtering_ordering_pagination_and_edits_do_not_bump_creation(): void
    {
        $owner = User::factory()->create();
        $old = $this->review($owner, 1, ['created_at' => '2020-01-01 00:00:00']);
        $a = $this->review($owner, 2, ['created_at' => '2021-01-01 00:00:00']);
        $b = $this->review($owner, 3, ['created_at' => '2021-01-01 00:00:00']);
        $this->review($owner, 4, ['visibility' => 'hidden']);
        $this->review($owner, 5)->delete();
        $this->review(User::factory()->create(), 6);
        $old->update(['body' => 'Edited old review']);
        $this->catalog();
        $this->get($this->url($owner, '?per_page=2'))->assertOk()->assertJsonPath('meta.total_results', 3)->assertJsonPath('meta.total_pages', 2)
            ->assertJsonPath('data.0.id', (string) $b->id)->assertJsonPath('data.1.id', (string) $a->id)->assertJsonCount(2, 'data');
        $this->get($this->url($owner, '?per_page=2&page=2'))->assertOk()->assertJsonPath('data.0.id', (string) $old->id)->assertJsonCount(1, 'data');
        Http::assertSentCount(2);
    }

    public function test_historical_reviews_ignore_activity_consent_and_never_backfill(): void
    {
        $owner = User::factory()->create();
        $this->review($owner, 1, ['created_at' => '2020-01-01 00:00:00']);
        $this->catalog();
        foreach ([false, true, false] as $sharing) {
            DB::table('user_activity_settings')->updateOrInsert(['user_id' => $owner->id], ['share_reviews' => $sharing, 'share_ratings' => false, 'share_collections' => false]);
            $this->get($this->url($owner))->assertOk()->assertJsonCount(1, 'data');
            $this->assertDatabaseCount('social_activities', 0);
        }
    }

    public static function invalidLinks(): array
    {
        return array_map(fn ($path) => [$path], ['0/reviews', '01/reviews', '-1/reviews', '2147483648/reviews', '1/reviews?page=0', '1/reviews?page=10001',
            '1/reviews?page=1.5', '1/reviews?per_page=0', '1/reviews?per_page=51', '1/reviews?other=1', '1/reviews?page[]=1']);
    }

    #[DataProvider('invalidLinks')]
    public function test_canonical_validation(string $path): void
    {
        $this->get('/api/v1/users/'.$path)->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
        Http::assertNothingSent();
    }

    public function test_get_body_is_rejected(): void
    {
        $this->json('GET', '/api/v1/users/1/reviews', ['page' => 1])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public static function spoilerFlags(): array
    {
        return [[false, false, false], [true, false, true], [false, true, true], [true, true, true]];
    }

    #[DataProvider('spoilerFlags')]
    public function test_author_and_moderator_spoilers_are_combined(bool $author, bool $moderator, bool $effective): void
    {
        $owner = User::factory()->create();
        $this->review($owner, 1, ['contains_spoilers' => $author, 'moderator_spoiler' => $moderator]);
        $this->catalog();
        $this->get($this->url($owner))->assertOk()->assertJsonPath('data.0.contains_spoilers', $effective)
            ->assertJsonMissingPath('data.0.moderator_spoiler')->assertJsonMissingPath('data.0.author_contains_spoilers');
    }

    public function test_community_read_throttle_is_shared_and_sanitized(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->get('/api/v1/users/2147483647')->assertNotFound();
        }
        $this->get('/api/v1/users/1/reviews')->assertTooManyRequests()->assertHeader('Retry-After')
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['message' => 'Too many requests.']);
        Http::assertNothingSent();
    }

    public function test_original_candidates_are_not_refilled_with_newly_created_reviews(): void
    {
        $owner = User::factory()->create();
        $review = $this->review($owner);
        $this->catalog(function () use ($owner, $review) {
            $review->delete();
            $this->review($owner, 2);
        });
        $this->get($this->url($owner))->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 1);
        Http::assertSentCount(1);
    }

    public function test_batch_budget_and_no_calls_for_empty_pages(): void
    {
        $owner = User::factory()->create();
        for ($i = 1; $i <= 51; $i++) {
            $this->review($owner, $i);
        }
        $this->catalog();
        $this->get($this->url($owner, '?per_page=50'))->assertOk()->assertJsonCount(50, 'data');
        Http::assertSentCount(1);
        $this->get($this->url($owner, '?page=10000'))->assertOk()->assertJsonPath('data', []);
        Http::assertSentCount(1);
    }

    public static function revocations(): array
    {
        return [['hidden'], ['deleted'], ['owner'], ['reference'], ['spoiler'], ['identity'], ['banned'], ['unverified'], ['pending'], ['subject_deleted']];
    }

    #[DataProvider('revocations')]
    public function test_fresh_projection_after_catalog(string $change): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $review = $this->review($owner);
        $this->catalog(function () use ($change, $owner, $other, $review) {
            match ($change) {
                'hidden' => $review->forceFill(['visibility' => 'hidden'])->save(),
                'deleted' => $review->delete(),
                'owner' => $review->forceFill(['user_id' => $other->id])->save(),
                'reference' => $review->forceFill(['tmdb_id' => 99])->save(),
                'spoiler' => $review->forceFill(['moderator_spoiler' => true, 'body' => 'Fresh body'])->save(),
                'identity' => $owner->forceFill(['username' => 'freshidentity'])->save(),
                'banned' => $owner->forceFill(['account_status' => 'banned'])->save(),
                'unverified' => $owner->forceFill(['email_verified_at' => null])->save(),
                'pending' => $owner->forceFill(['invitation_pending' => true])->save(),
                'subject_deleted' => $owner->delete(),
            };
        });
        $response = $this->get($this->url($owner));
        if (in_array($change, ['banned', 'unverified', 'pending', 'subject_deleted'])) {
            $response->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        } elseif (in_array($change, ['hidden', 'deleted', 'owner'])) {
            $response->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 0);
        } elseif ($change === 'reference') {
            $response->assertOk()->assertJsonPath('data.0.tmdb_id', 99)->assertJsonPath('data.0.movie', null)->assertJsonPath('data.0.metadata_status', 'missing');
        } elseif ($change === 'spoiler') {
            $response->assertOk()->assertJsonPath('data.0.contains_spoilers', true)->assertJsonPath('data.0.body', 'Fresh body');
        } else {
            $response->assertOk()->assertJsonPath('data.0.author.username', 'freshidentity');
        }
        Http::assertSentCount(1);
    }

    public function test_missing_and_unavailable_movie_metadata_preserve_reviews(): void
    {
        $owner = User::factory()->create();
        $this->review($owner);
        $this->catalog(missing: true);
        $this->get($this->url($owner))->assertOk()->assertJsonPath('data.0.movie', null)->assertJsonPath('data.0.metadata_status', 'missing')->assertJsonPath('meta.metadata_unavailable', false);
        Http::swap(new Factory);
        Http::fake(['*' => Http::response([], 503)]);
        $this->get($this->url($owner))->assertOk()->assertJsonPath('data.0.movie', null)->assertJsonPath('data.0.metadata_status', 'unavailable')->assertJsonPath('meta.metadata_unavailable', true);
    }

    public function test_sql_budget_does_not_grow_with_page_size(): void
    {
        $owner = User::factory()->create();
        $this->catalog();
        $queries = [];
        DB::listen(function ($query) use (&$queries) {
            $queries[] = $query->sql;
        });
        app(ReviewService::class)->publicListing($owner->id, 1, 20);
        $this->assertCount(4, $queries);
        Http::assertNothingSent();
        for ($i = 1; $i <= 50; $i++) {
            $this->review($owner, $i);
        }
        foreach ([1, 20, 50] as $size) {
            $queries = [];
            app(ReviewService::class)->publicListing($owner->id, 1, $size);
            $this->assertCount(6, $queries);
            $this->assertStringContainsString('visibility', $queries[1]);
            $this->assertStringContainsString('exists', $queries[1]);
        }
        Http::assertSentCount(3);
        $queries = [];
        $this->get($this->url($owner, '?per_page=50'))->assertOk()->assertJsonCount(50, 'data');
        $this->assertCount(6, $queries, 'Serializing resources must not lazy-load each author.');
    }

    public function test_unexpected_failures_are_sanitized(): void
    {
        $this->mock(ReviewService::class)->shouldReceive('publicListing')->andThrow(new \RuntimeException('private diagnostic'));
        $this->get('/api/v1/users/1/reviews')->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
    }
}

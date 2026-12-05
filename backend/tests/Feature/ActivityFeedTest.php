<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\SocialActivity;
use App\Models\User;
use App\Services\ActivityPrivacyService;
use App\Services\ActivityReadService;
use App\Services\RatingService;
use App\Support\ActivityCursor;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActivityFeedTest extends TestCase
{
    use RefreshDatabase;

    private const FEED = '/api/v1/me/activity';

    private const EVERYONE = '/api/v1/community/activity';

    private array $batches = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        Http::preventStrayRequests();
        $this->catalog();
    }

    private function actor(): User
    {
        $actor = User::factory()->create();
        DB::table('user_activity_settings')->insert(['user_id' => $actor->id, 'share_reviews' => true, 'share_ratings' => true, 'share_collections' => true]);

        return $actor;
    }

    private function publicUrl(User|int $actor): string
    {
        return '/api/v1/users/'.($actor instanceof User ? $actor->id : $actor).'/activity';
    }

    private function follow(User $viewer, User $actor): void
    {
        DB::table('user_follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $actor->id]);
    }

    /** Controlled explicit-index fixtures, never historical source reconstruction. */
    private function activityFixture(User $actor, string $kind, int $movie = 550): array
    {
        $source = match ($kind) {
            'review' => $actor->reviews()->create(['tmdb_id' => $movie, 'body' => 'Synthetic review', 'contains_spoilers' => false]),
            'rating' => $actor->movieRatings()->create(['tmdb_id' => $movie, 'rating' => 4]),
            'collection' => $actor->collections()->create(['name' => 'Public fixture', 'description' => 'Synthetic description', 'visibility' => 'public']),
        };
        if ($source instanceof Collection) {
            foreach ([$movie, $movie + 1, $movie + 2] as $id) {
                $source->movies()->create(['tmdb_id' => $id]);
            }
        }
        $id = DB::table('social_activities')->insertGetId(['user_id' => $actor->id, 'kind' => $kind,
            'source_id' => $source->id, 'occurred_at' => '2026-11-27 10:00:00']);

        return ['source' => $source, 'id' => (string) $id, 'kind' => $kind];
    }

    private function movie(int $id): array
    {
        return ['tmdb_id' => $id, 'title' => 'Movie '.$id, 'overview' => null, 'poster_path' => '/fixture.jpg',
            'backdrop_path' => null, 'release_date' => null, 'tmdb_rating' => 8.4, 'tmdb_vote_count' => 100];
    }

    private function catalog(?callable $change = null, array $missing = [], array $outages = []): void
    {
        Http::swap(new Factory);
        Http::preventStrayRequests();
        $done = false;
        Http::fake(function (Request $request) use ($change, $missing, $outages, &$done) {
            $this->assertSame('http://catalog.test/api/internal/v1/movies/summaries', $request->url());
            $this->assertSame('POST', $request->method());
            $this->assertSame(['tmdb_ids'], array_keys($request->data()), 'Only movie IDs may cross the Catalog boundary.');
            $ids = $request->data()['tmdb_ids'];
            $this->assertLessThanOrEqual(50, count($ids));
            $this->assertSame(array_values(array_unique($ids)), $ids);
            $this->batches[] = $ids;
            if ($change && ! $done) {
                $done = true;
                $change();
            }
            if (in_array(count($this->batches), $outages, true)) {
                return Http::response([], 503);
            }
            $absent = array_values(array_intersect($ids, $missing));
            $movies = array_map(fn ($id) => $this->movie($id), array_values(array_diff($ids, $missing)));

            return Http::response(['data' => $movies, 'meta' => ['requested_count' => count($ids),
                'returned_count' => count($movies), 'missing_tmdb_ids' => $absent]]);
        });
    }

    public function test_guest_public_audience_and_private_follow_scope_are_distinct(): void
    {
        $actor = $this->actor();
        $activity = $this->activityFixture($actor, 'rating');
        $viewer = User::factory()->create();
        $this->get(self::FEED)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->get($this->publicUrl($actor))->assertOk()->assertJsonPath('data.0.id', $activity['id'])
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($viewer, 'web')->get(self::FEED)->assertOk()->assertExactJson(['data' => [],
            'meta' => ['per_page' => 20, 'next_cursor' => null, 'metadata_unavailable' => false]]);
        $this->follow($viewer, $actor);
        $this->get(self::FEED)->assertOk()->assertJsonPath('data.0.id', $activity['id']);
        DB::table('user_follows')->where('follower_id', $viewer->id)->delete();
        $this->get(self::FEED)->assertJsonCount(0, 'data');
        $this->follow($viewer, $actor);
        $this->get(self::FEED)->assertJsonPath('data.0.id', $activity['id']);
        $this->activityFixture($viewer, 'rating', 551);
        $this->get(self::FEED)->assertJsonCount(1, 'data');
    }

    public function test_everyone_pages_across_eligible_actors_and_rejects_following_cursors(): void
    {
        $review = $this->activityFixture($this->actor(), 'review');
        $rating = $this->activityFixture($this->actor(), 'rating');
        $actor = $this->actor();
        $this->activityFixture($actor, 'review')['source']->forceFill(['visibility' => 'hidden'])->save();
        $this->activityFixture($actor, 'collection')['source']->update(['visibility' => 'private']);
        $this->activityFixture($actor, 'rating', 551);
        DB::table('user_activity_settings')->where('user_id', $actor->id)->update(['share_ratings' => false]);
        $unverified = $this->actor();
        $this->activityFixture($unverified, 'rating');
        $unverified->forceFill(['email_verified_at' => null])->save();
        $banned = $this->actor();
        $this->activityFixture($banned, 'collection');
        $banned->forceFill(['account_status' => User::STATUS_BANNED])->save();

        $page = $this->get(self::EVERYONE.'?per_page=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $rating['id']);
        $cursor = $page->json('meta.next_cursor');
        $this->get(self::EVERYONE.'?per_page=1&cursor='.$cursor)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $review['id'])->assertJsonPath('meta.next_cursor', null);
        $this->get(self::EVERYONE.'?kind=review')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $review['id']);
        $this->get(self::EVERYONE.'?kind=watched')->assertUnprocessable();
        $this->get(self::EVERYONE.'?cursor='.ActivityCursor::encode($rating['id']))->assertUnprocessable();
        $this->actingAs(User::factory()->create(), 'web')->get(self::FEED.'?cursor='.$cursor)->assertUnprocessable();
        $this->get(self::FEED)->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_everyone_rechecks_withdrawn_rows_after_a_single_catalog_batch(): void
    {
        $actor = $this->actor();
        $this->activityFixture($actor, 'review');
        $rating = $this->activityFixture($this->actor(), 'rating', 603);
        $this->catalog(fn () => DB::table('user_activity_settings')->where('user_id', $actor->id)->update(['share_reviews' => false]));

        $this->get(self::EVERYONE)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $rating['id']);
        $this->assertCount(1, $this->batches);
        $this->assertEqualsCanonicalizing([550, 603], $this->batches[0]);
    }

    public function test_exact_discriminated_projection_and_effective_spoilers_are_public_even_for_owner(): void
    {
        $actor = $this->actor();
        $review = $this->activityFixture($actor, 'review');
        $rating = $this->activityFixture($actor, 'rating');
        $collection = $this->activityFixture($actor, 'collection');
        $review['source']->forceFill(['moderator_spoiler' => true])->save();
        $identity = ['id' => $actor->id, 'username' => $actor->username, 'avatar_url' => null];
        $response = $this->actingAs($actor, 'web')->get($this->publicUrl($actor))->assertOk()->assertJsonCount(3, 'data');
        $data = $response->json('data');
        $this->assertSame(['id' => $rating['id'], 'kind' => 'rating', 'occurred_at' => '2026-11-27T10:00:00.000000Z',
            'actor' => $identity, 'rating' => ['tmdb_id' => 550, 'rating' => 4], 'movie' => $this->movie(550), 'metadata_status' => 'available'], $data[1]);
        $this->assertSame(['id' => $review['id'], 'kind' => 'review', 'occurred_at' => '2026-11-27T10:00:00.000000Z',
            'actor' => $identity, 'review' => ['id' => (string) $review['source']->id, 'tmdb_id' => 550, 'body' => 'Synthetic review',
                'contains_spoilers' => true, 'created_at' => $review['source']->created_at->toISOString(), 'updated_at' => $review['source']->fresh()->updated_at->toISOString()],
            'movie' => $this->movie(550), 'metadata_status' => 'available'], $data[2]);
        $this->assertSame(['id' => $collection['id'], 'kind' => 'collection', 'occurred_at' => '2026-11-27T10:00:00.000000Z',
            'actor' => $identity, 'collection' => ['id' => $collection['source']->id, 'name' => 'Public fixture', 'description' => 'Synthetic description',
                'movie_count' => 3, 'creator' => $identity, 'preview_movies' => [
                    ['tmdb_id' => 552, 'title' => 'Movie 552', 'poster_path' => '/fixture.jpg'],
                    ['tmdb_id' => 551, 'title' => 'Movie 551', 'poster_path' => '/fixture.jpg'],
                    ['tmdb_id' => 550, 'title' => 'Movie 550', 'poster_path' => '/fixture.jpg']]]], $data[0]);
        $this->assertCount(1, $this->batches);
        $this->assertEqualsCanonicalizing([550, 551, 552], $this->batches[0]);
    }

    public static function combinations(): array
    {
        $cases = [];
        for ($i = 0; $i < 8; $i++) {
            $cases[] = [(bool) ($i & 1), (bool) ($i & 2), (bool) ($i & 4)];
        }

        return $cases;
    }

    #[DataProvider('combinations')]
    public function test_both_endpoints_enforce_all_eight_current_category_combinations(bool $review, bool $rating, bool $collection): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $this->follow($viewer, $actor);
        foreach (['review', 'rating', 'collection'] as $kind) {
            $this->activityFixture($actor, $kind);
        }
        DB::table('user_activity_settings')->where('user_id', $actor->id)->update(['share_reviews' => $review, 'share_ratings' => $rating, 'share_collections' => $collection]);
        $expected = array_keys(array_filter(['review' => $review, 'rating' => $rating, 'collection' => $collection]));
        foreach ([$this->publicUrl($actor), self::FEED] as $url) {
            $response = $this->actingAs($viewer, 'web')->get($url)->assertOk();
            $this->assertEqualsCanonicalizing($expected, array_column($response->json('data'), 'kind'));
        }
    }

    public static function viewers(): array
    {
        $cases = [];
        foreach (['user', 'moderator', 'admin'] as $role) {
            foreach (['active', 'restricted', 'banned', 'deactivated', 'unverified', 'pending'] as $state) {
                $cases[] = [$role, $state];
            }
        }

        return $cases;
    }

    private function state(User $user, string $state): void
    {
        DB::table('users')->where('id', $user->id)->update(match ($state) {
            'unverified' => ['email_verified_at' => null], 'pending' => ['invitation_pending' => true],
            default => ['account_status' => $state],
        });
    }

    #[DataProvider('viewers')]
    public function test_viewer_access_has_no_role_bypass(string $role, string $state): void
    {
        $actor = $this->actor();
        $this->activityFixture($actor, 'rating');
        $viewer = User::factory()->create(['role' => $role]);
        $this->follow($viewer, $actor);
        $this->state($viewer, $state);
        $response = $this->actingAs($viewer, 'web')->get(self::FEED)->assertHeader('Cache-Control', 'no-store, private');
        if (in_array($state, ['active', 'restricted'], true)) {
            $response->assertOk()->assertJsonCount(1, 'data');
        } else {
            $response->assertForbidden();
            if (in_array($state, ['banned', 'deactivated'], true)) {
                $response->assertJsonPath('code', 'ACCOUNT_'.strtoupper($state));
            }
            Http::assertNothingSent();
        }
    }

    public static function subjects(): array
    {
        return [['restricted'], ['banned'], ['deactivated'], ['unverified'], ['pending']];
    }

    #[DataProvider('subjects')]
    public function test_subject_eligibility_and_restoration_preserve_only_consented_activity(string $state): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create(['role' => 'admin']);
        $this->follow($viewer, $actor);
        $entry = $this->activityFixture($actor, 'rating');
        $this->state($actor, $state);
        $public = $this->get($this->publicUrl($actor));
        if ($state === 'restricted') {
            $public->assertOk()->assertJsonPath('data.0.id', $entry['id']);
        } else {
            $public->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        }
        $this->actingAs($viewer, 'web')->get(self::FEED)->assertOk()->assertJsonCount($state === 'restricted' ? 1 : 0, 'data');
        DB::table('users')->where('id', $actor->id)->update(['account_status' => 'active', 'email_verified_at' => now(), 'invitation_pending' => false]);
        $this->get(self::FEED)->assertJsonPath('data.0.id', $entry['id']);
        app(ActivityPrivacyService::class)->update($actor, ['share_ratings' => false]);
        app(ActivityPrivacyService::class)->update($actor, ['share_ratings' => true]);
        $this->get($this->publicUrl($actor))->assertJsonCount(0, 'data');
        $this->get(self::FEED)->assertJsonCount(0, 'data');
    }

    public function test_missing_subject_missing_preferences_and_unrecorded_history_are_not_exposed(): void
    {
        $this->get($this->publicUrl(2147483647))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $actor = $this->actor();
        $actor->reviews()->create(['tmdb_id' => 550, 'body' => 'Historical private action']);
        $actor->movieRatings()->create(['tmdb_id' => 550, 'rating' => 5]);
        $actor->collections()->create(['name' => 'Historical public collection', 'visibility' => 'public']);
        $this->get($this->publicUrl($actor))->assertOk()->assertJsonCount(0, 'data');
        $this->activityFixture($actor, 'rating', 551);
        DB::table('user_activity_settings')->where('user_id', $actor->id)->delete();
        $this->get($this->publicUrl($actor))->assertJsonCount(0, 'data');
        Http::assertNothingSent();
    }

    public function test_source_authorization_happens_before_pagination_and_hidden_restore_keeps_position(): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $other = $this->actor();
        $this->follow($viewer, $actor);
        $first = $this->activityFixture($actor, 'rating', 550);
        $second = $this->activityFixture($actor, 'rating', 551);
        $hidden = $this->activityFixture($actor, 'review', 552);
        $hidden['source']->forceFill(['visibility' => 'hidden'])->save();
        $deleted = $this->activityFixture($actor, 'review', 553);
        $deleted['source']->delete();
        $private = $this->activityFixture($actor, 'collection');
        $private['source']->update(['visibility' => 'private']);
        $system = $this->activityFixture($actor, 'collection');
        $system['source']->update(['system_key' => 'future-system']);
        $favorites = $actor->collections()->where('system_key', 'favorites')->sole();
        $favorites->update(['visibility' => 'public']);
        DB::table('social_activities')->insert(['user_id' => $actor->id, 'kind' => 'collection', 'source_id' => $favorites->id]);
        $foreign = $this->activityFixture($other, 'rating', 554);
        DB::table('social_activities')->where('id', $foreign['id'])->update(['user_id' => $actor->id]);
        $this->activityFixture($other, 'review', 555);
        DB::table('social_activities')->insert(['user_id' => $actor->id, 'kind' => 'review', 'source_id' => 2147483647]);
        $response = $this->actingAs($viewer, 'web')->get(self::FEED.'?per_page=1')->assertOk()->assertJsonPath('data.0.id', $second['id']);
        $cursor = $response->json('meta.next_cursor');
        $this->get(self::FEED.'?per_page=1&cursor='.$cursor)->assertJsonPath('data.0.id', $first['id'])->assertJsonPath('meta.next_cursor', null);
        $hidden['source']->forceFill(['visibility' => 'visible'])->save();
        $this->get(self::FEED.'?per_page=1')->assertJsonPath('data.0.id', $hidden['id']);
    }

    public static function invalidQueries(): array
    {
        return [['page=1'], ['viewer_id=1'], ['user_id=1'], ['id=1'], ['followed_id=1'], ['per_page=0'], ['per_page=51'],
            ['per_page=1.5'], ['per_page[]=1'], ['cursor='], ['cursor[]=x'], ['cursor=invalid'], ['cursor='.str_repeat('a', 1000)],
            ['cursor='.base64_encode('v1:0')], ['cursor='.base64_encode('v1:01')], ['cursor='.base64_encode('v2:10')],
            ['cursor='.base64_encode('v1:18446744073709551616')], ['cursor='.rawurlencode(ActivityCursor::encode('10').'=')]];
    }

    #[DataProvider('invalidQueries')]
    public function test_strict_query_validation_on_both_endpoints(string $query): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        foreach ([self::FEED, $this->publicUrl($actor)] as $url) {
            $this->get($url.'?'.$query)->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
        }
        Http::assertNothingSent();
    }

    public static function bodies(): array
    {
        return [['{}'], ['[]'], ['null'], [' ']];
    }

    #[DataProvider('bodies')]
    public function test_get_bodies_are_rejected_without_an_accept_header(string $body): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        foreach ([self::FEED, $this->publicUrl($actor)] as $url) {
            $this->call('GET', $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertUnprocessable()
                ->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_invalid_subject_identifiers_use_existing_validation(): void
    {
        foreach (['0', '-1', 'abc', '1.5', '2147483648'] as $id) {
            $this->get('/api/v1/users/'.$id.'/activity')->assertUnprocessable();
        }
    }

    public function test_cursor_preserves_bigint_precision_and_forward_pages_ignore_new_insertions(): void
    {
        $actor = $this->actor();
        $a = $this->activityFixture($actor, 'rating', 550);
        $b = $this->activityFixture($actor, 'review', 551);
        DB::table('social_activities')->where('id', $a['id'])->update(['id' => '9007199254740992']);
        DB::table('social_activities')->where('id', $b['id'])->update(['id' => '9007199254740993']);
        $first = $this->get($this->publicUrl($actor).'?per_page=1')->assertJsonPath('data.0.id', '9007199254740993');
        $cursor = $first->json('meta.next_cursor');
        $this->assertSame('9007199254740993', ActivityCursor::decode($cursor));
        $new = $this->activityFixture($actor, 'collection');
        DB::table('social_activities')->where('id', $new['id'])->update(['id' => '9007199254740994']);
        $this->get($this->publicUrl($actor).'?per_page=1&cursor='.$cursor)->assertJsonPath('data.0.id', '9007199254740992')
            ->assertJsonPath('meta.next_cursor', null);
        $this->assertSame('9223372036854775807', ActivityCursor::decode(ActivityCursor::encode('9223372036854775807')));
        $this->assertSame('18446744073709551615', ActivityCursor::decode(ActivityCursor::encode('18446744073709551615')));
        $this->get($this->publicUrl($actor).'?per_page=1&cursor='.ActivityCursor::encode('18446744073709551615'))
            ->assertOk()->assertJsonPath('data.0.id', '9007199254740994');
    }

    public static function revocations(): array
    {
        $cases = [['review', 'disable'], ['rating', 'disable'], ['collection', 'disable'], ['review', 'hidden'],
            ['review', 'delete'], ['rating', 'delete'], ['collection', 'delete'], ['review', 'foreign'],
            ['rating', 'foreign'], ['collection', 'foreign'], ['rating', 'replace'], ['collection', 'private'],
            ['collection', 'system'], ['rating', 'banned'], ['rating', 'deactivated'], ['rating', 'unverified'], ['rating', 'pending']];

        return array_merge(array_map(fn ($case) => [...$case, false], $cases), array_map(fn ($case) => [...$case, true], $cases));
    }

    #[DataProvider('revocations')]
    public function test_catalog_time_revocations_never_serialize_original_unauthorized_candidates(string $kind, string $change, bool $publicRead): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $other = $this->actor();
        $this->follow($viewer, $actor);
        $entry = $this->activityFixture($actor, $kind);
        $this->catalog(function () use ($actor, $other, $entry, $kind, $change): void {
            $source = $entry['source'];
            match ($change) {
                'disable' => app(ActivityPrivacyService::class)->update($actor, [SocialActivity::PRIVACY_SETTINGS[$kind] => false]),
                'hidden' => DB::table('reviews')->where('id', $source->id)->update(['visibility' => 'hidden']),
                'delete' => $source->delete(),
                'foreign' => DB::table($source->getTable())->where('id', $source->id)->update(['user_id' => $other->id]),
                'replace' => app(RatingService::class)->put($actor, 550, 5),
                'private' => $source->update(['visibility' => 'private']),
                'system' => $source->update(['system_key' => 'future-system']),
                default => $this->state($actor, $change),
            };
        });
        $response = $this->actingAs($viewer, 'web')->get($publicRead ? $this->publicUrl($actor) : self::FEED);
        if ($publicRead && in_array($change, ['banned', 'deactivated', 'unverified', 'pending'], true)) {
            $response->assertNotFound();
        } else {
            $response->assertOk()->assertJsonCount(0, 'data');
        }
        $public = $this->get($this->publicUrl($actor));
        if (in_array($change, ['banned', 'deactivated', 'unverified', 'pending'], true)) {
            $public->assertNotFound();
        } elseif ($change === 'replace') {
            $public->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.rating.rating', 5);
            $this->assertNotSame($entry['id'], $public->json('data.0.id'));
        } else {
            $public->assertOk()->assertJsonCount(0, 'data');
        }
    }

    public function test_public_subject_is_rechecked_during_its_own_enrichment(): void
    {
        $actor = $this->actor();
        $this->activityFixture($actor, 'rating');
        $this->catalog(fn () => $this->state($actor, 'banned'));
        $this->get($this->publicUrl($actor))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
    }

    public static function viewerRevocations(): array
    {
        return [['unfollow', 200], ['banned', 403], ['deactivated', 403], ['unverified', 403], ['pending', 403], ['delete', 401]];
    }

    #[DataProvider('viewerRevocations')]
    public function test_viewer_authorization_is_rechecked_after_catalog(string $change, int $status): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $this->follow($viewer, $actor);
        $this->activityFixture($actor, 'rating');
        $this->catalog(function () use ($actor, $viewer, $change): void {
            match ($change) {
                'unfollow' => DB::table('user_follows')->where('follower_id', $viewer->id)->where('followed_id', $actor->id)->delete(),
                'delete' => $viewer->delete(), default => $this->state($viewer, $change),
            };
        });
        $response = $this->actingAs($viewer, 'web')->get(self::FEED)->assertStatus($status)->assertHeader('Cache-Control', 'no-store, private');
        if ($status === 200) {
            $response->assertJsonCount(0, 'data');
        }
    }

    public function test_current_identity_body_spoilers_and_movie_reference_replace_stale_projections(): void
    {
        $actor = $this->actor();
        $review = $this->activityFixture($actor, 'review');
        $this->catalog(function () use ($actor, $review): void {
            DB::table('users')->where('id', $actor->id)->update(['username' => 'current_member', 'avatar_url' => '/avatars/'.$actor->id.'/'.str_repeat('a', 32).'.webp']);
            DB::table('reviews')->where('id', $review['source']->id)->update(['body' => 'Current body', 'moderator_spoiler' => true, 'tmdb_id' => 599]);
        });
        $response = $this->get($this->publicUrl($actor))->assertOk()->assertJsonPath('data.0.actor.username', 'current_member')
            ->assertJsonPath('data.0.actor.avatar_url', rtrim(config('app.url'), '/').'/avatars/'.$actor->id.'/'.str_repeat('a', 32).'.webp')
            ->assertJsonPath('data.0.review.body', 'Current body')->assertJsonPath('data.0.review.contains_spoilers', true)
            ->assertJsonPath('data.0.review.tmdb_id', 599)->assertJsonPath('data.0.movie', null)->assertJsonPath('data.0.metadata_status', 'missing');
        $this->assertCount(1, $this->batches);
        $response->assertJsonMissingPath('data.0.review.moderator_spoiler')->assertJsonMissingPath('data.0.actor.email');
    }

    public function test_current_collection_previews_and_creator_do_not_reuse_obsolete_movie_metadata(): void
    {
        $actor = $this->actor();
        $collection = $this->activityFixture($actor, 'collection')['source'];
        $this->catalog(function () use ($actor, $collection): void {
            DB::table('users')->where('id', $actor->id)->update(['username' => 'current_creator', 'avatar_url' => 'javascript:blocked']);
            $collection->update(['name' => 'Current name', 'description' => 'Current description']);
            $collection->movies()->delete();
            $collection->movies()->create(['tmdb_id' => 599]);
        });
        $this->get($this->publicUrl($actor))->assertOk()->assertJsonPath('data.0.collection.name', 'Current name')
            ->assertJsonPath('data.0.collection.movie_count', 1)->assertJsonPath('data.0.collection.creator.username', 'current_creator')
            ->assertJsonPath('data.0.actor.avatar_url', null)->assertJsonPath('data.0.collection.preview_movies', [
                ['tmdb_id' => 599, 'title' => null, 'poster_path' => null],
            ]);
        $this->assertCount(1, $this->batches);
    }

    public function test_empty_revalidated_page_advances_using_last_scanned_boundary_without_refilling(): void
    {
        $actor = $this->actor();
        $old = $this->activityFixture($actor, 'review', 550);
        $middle = $this->activityFixture($actor, 'review', 551);
        $new = $this->activityFixture($actor, 'review', 552);
        $this->catalog(function () use ($middle, $new): void {
            DB::table('reviews')->whereIn('id', [$middle['source']->id, $new['source']->id])->update(['visibility' => 'hidden']);
        });
        $response = $this->get($this->publicUrl($actor).'?per_page=2')->assertOk()->assertJsonCount(0, 'data');
        $cursor = $response->json('meta.next_cursor');
        $this->assertSame($middle['id'], ActivityCursor::decode($cursor));
        $this->assertCount(1, $this->batches);
        $this->get($this->publicUrl($actor).'?per_page=2&cursor='.$cursor)->assertJsonPath('data.0.id', $old['id'])->assertJsonPath('meta.next_cursor', null);
    }

    public function test_max_page_deduplicates_batches_and_has_fixed_six_query_domain_budget(): void
    {
        $actor = $this->actor();
        for ($i = 0; $i < 51; $i++) {
            $this->activityFixture($actor, 'collection', 1000 + $i * 3);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = app(ActivityReadService::class)->profile($actor->id, 50, null);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(50, $result['entries']);
        $this->assertNotNull($result['meta']['next_cursor']);
        $this->assertCount(6, $queries);
        $this->assertCount(3, $this->batches);
        $this->assertCount(150, array_unique(array_merge(...$this->batches)));
        $viewer = User::factory()->create();
        $this->follow($viewer, $actor);
        $this->batches = [];
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = app(ActivityReadService::class)->following($viewer, 50, null);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(6, $queries);
        $this->assertCount(3, $this->batches);
        $this->assertCount(50, $result['entries']);
    }

    public function test_empty_and_single_item_pages_have_bounded_queries_and_no_n_plus_one_serialization(): void
    {
        $actor = $this->actor();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $result = app(ActivityReadService::class)->profile($actor->id, 50, null);
        $this->assertCount(3, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertCount(0, $result['entries']);
        Http::assertNothingSent();
        $this->activityFixture($actor, 'rating');
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($this->publicUrl($actor))->assertOk()->assertJsonCount(1, 'data');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(4, $queries, 'Resources must not lazy-load actors or sources.');
    }

    public function test_missing_and_partial_outage_preserve_meaningful_references(): void
    {
        $actor = $this->actor();
        for ($i = 0; $i < 50; $i++) {
            $this->activityFixture($actor, 'rating', 1000 + $i);
        }
        $this->catalog(null, [1049]);
        $this->get($this->publicUrl($actor).'?per_page=50')->assertOk()->assertJsonPath('data.0.movie', null)
            ->assertJsonPath('data.0.metadata_status', 'missing')->assertJsonPath('meta.metadata_unavailable', false);
        $this->batches = [];
        $this->catalog(null, [], [1]);
        $this->get($this->publicUrl($actor).'?per_page=50')->assertOk()->assertJsonCount(50, 'data')
            ->assertJsonPath('data.0.rating.tmdb_id', 1049)->assertJsonPath('data.0.metadata_status', 'unavailable')
            ->assertJsonPath('meta.metadata_unavailable', true);
    }

    public function test_partial_three_batch_outage_does_not_erase_collections_or_other_metadata(): void
    {
        $actor = $this->actor();
        for ($i = 0; $i < 50; $i++) {
            $this->activityFixture($actor, 'collection', 1000 + $i * 3);
        }
        $this->catalog(null, [], [2]);
        $response = $this->get($this->publicUrl($actor).'?per_page=50')->assertOk()->assertJsonCount(50, 'data')
            ->assertJsonPath('meta.metadata_unavailable', true);
        $previews = collect($response->json('data'))->pluck('collection.preview_movies')->flatten(1);
        $this->assertSame(100, $previews->whereNotNull('title')->count());
        $this->assertSame(50, $previews->whereNull('title')->count());
        $this->assertCount(3, $this->batches);
    }

    public function test_restricted_rating_mutation_is_denied_and_old_public_value_does_not_change(): void
    {
        $actor = $this->actor();
        $entry = $this->activityFixture($actor, 'rating');
        $this->state($actor, 'restricted');
        $this->actingAs($actor, 'web')->putJson('/api/v1/me/ratings/550', ['rating' => 1])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->get($this->publicUrl($actor))->assertJsonPath('data.0.id', $entry['id'])->assertJsonPath('data.0.rating.rating', 4);
        $this->assertSame(4, $entry['source']->fresh()->rating);
    }

    public function test_shared_throttles_no_store_and_sanitized_unexpected_errors(): void
    {
        $actor = $this->actor();
        $this->actingAs($actor, 'web');
        for ($i = 0; $i < 120; $i++) {
            $this->get('/api/v1/me/access')->assertOk();
        }
        $this->get(self::FEED)->assertTooManyRequests()->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store, private');
        for ($i = 0; $i < 120; $i++) {
            $this->get('/api/v1/users/2147483647')->assertNotFound();
        }
        $this->get($this->publicUrl($actor))->assertTooManyRequests()->assertHeader('Retry-After')
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['message' => 'Too many requests.']);
    }

    public static function categoryReads(): array
    {
        return [['review', false], ['rating', false], ['collection', false], ['review', true], ['rating', true], ['collection', true]];
    }

    #[DataProvider('categoryReads')]
    public function test_category_filters_before_cursor_selection_and_catalog(string $kind, bool $public): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $this->follow($viewer, $actor);
        $older = $this->activityFixture($actor, $kind, 550);
        $newer = $this->activityFixture($actor, $kind, 560);
        $this->activityFixture($actor, $kind === 'review' ? 'rating' : 'review', 999);
        if (! $public) {
            $this->actingAs($viewer, 'web');
        }
        $url = $public ? $this->publicUrl($actor) : self::FEED;
        $first = $this->get($url.'?kind='.$kind.'&per_page=1')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.kind', $kind)->assertJsonPath('data.0.id', $newer['id']);
        $cursor = $first->json('meta.next_cursor');
        $this->assertSame($newer['id'], ActivityCursor::decode($cursor));
        $this->assertSame($kind === 'collection' ? [562, 561, 560] : [560], $this->batches[0]);
        $this->get($url.'?kind='.$kind.'&per_page=1&cursor='.$cursor)->assertOk()->assertJsonPath('data.0.id', $older['id'])
            ->assertJsonPath('meta.next_cursor', null);
        $this->get($url)->assertOk()->assertJsonCount(3, 'data');
    }

    public static function invalidCategories(): array
    {
        return [['all'], ['reviews'], ['REVIEW'], [''], ['rat%20ing'], ['0'], ['%5B%5D'], ['review&kind[]=rating']];
    }

    #[DataProvider('invalidCategories')]
    public function test_invalid_categories_are_rejected_on_both_endpoints(string $kind): void
    {
        $viewer = User::factory()->create();
        $this->actingAs($viewer, 'web');
        foreach ([self::FEED, $this->publicUrl($viewer)] as $url) {
            $this->get($url.'?kind='.$kind)->assertUnprocessable()->assertJsonValidationErrors('kind');
        }
        $this->assertSame([], $this->batches);
    }

    #[DataProvider('categoryReads')]
    public function test_filtered_revocation_keeps_short_page_boundary_without_refilling(string $kind, bool $public): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $this->follow($viewer, $actor);
        $this->activityFixture($actor, $kind, 550);
        $newer = $this->activityFixture($actor, $kind, 560);
        $this->catalog(function () use ($newer): void {
            $newer['source']->delete();
        });
        if (! $public) {
            $this->actingAs($viewer, 'web');
        }
        $response = $this->get(($public ? $this->publicUrl($actor) : self::FEED).'?kind='.$kind.'&per_page=1')->assertOk()->assertJsonPath('data', []);
        $this->assertSame($newer['id'], ActivityCursor::decode($response->json('meta.next_cursor')));
        $this->assertCount(1, $this->batches);
    }

    public function test_filter_is_rechecked_when_an_original_activity_changes_kind_during_catalog(): void
    {
        $actor = $this->actor();
        $review = $this->activityFixture($actor, 'review', 550);
        $rating = $actor->movieRatings()->create(['tmdb_id' => 550, 'rating' => 4]);
        $this->catalog(function () use ($review, $rating) {
            DB::table('social_activities')->where('id', $review['id'])->update(['kind' => 'rating', 'source_id' => $rating->id]);
        });
        $this->get($this->publicUrl($actor).'?kind=review')->assertOk()->assertJsonPath('data', []);
    }

    public function test_cursor_can_be_reused_as_an_id_boundary_in_another_category(): void
    {
        $actor = $this->actor();
        $oldRating = $this->activityFixture($actor, 'rating', 550);
        $review = $this->activityFixture($actor, 'review', 551);
        $this->activityFixture($actor, 'rating', 552);
        $this->get($this->publicUrl($actor).'?kind=rating&cursor='.ActivityCursor::encode($review['id']))->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $oldRating['id']);
    }

    #[DataProvider('categoryReads')]
    public function test_filtered_query_and_catalog_budgets_are_bounded(string $kind, bool $public): void
    {
        $actor = $this->actor();
        $viewer = User::factory()->create();
        $this->follow($viewer, $actor);
        for ($i = 0; $i < 50; $i++) {
            $this->activityFixture($actor, $kind, 1000 + $i * 3);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $service = app(ActivityReadService::class);
        $result = $public ? $service->profile($actor->id, 50, null, $kind) : $service->following($viewer, 50, null, $kind);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(50, $result['entries']);
        $this->assertCount($kind === 'collection' ? 6 : 4, $queries);
        $this->assertCount($kind === 'collection' ? 3 : 1, $this->batches);
        $this->assertCount($kind === 'collection' ? 150 : 50, array_unique(array_merge(...$this->batches)));
        $this->catalog();
        $empty = $service->profile($actor->id, 20, null, $kind === 'review' ? 'rating' : 'review');
        $this->assertCount(0, $empty['entries']);
        Http::assertNothingSent();
    }

    public function test_unexpected_public_failure_is_sanitized_without_accept_header(): void
    {
        $this->mock(ActivityReadService::class)->shouldReceive('profile')->andThrow(new \RuntimeException('Private SQL/config diagnostic'));
        $this->get($this->publicUrl(1))->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
    }
}

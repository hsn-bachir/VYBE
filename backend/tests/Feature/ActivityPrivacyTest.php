<?php

namespace Tests\Feature;

use App\Models\ActivityPrivacySetting;
use App\Models\User;
use App\Services\ActivityPrivacyService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class ActivityPrivacyTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/me/activity-privacy';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
        } finally {
            parent::tearDown();
        }
    }

    private function preferences(bool $reviews = false, bool $ratings = false, bool $collections = false): array
    {
        return ['share_reviews' => $reviews, 'share_ratings' => $ratings, 'share_collections' => $collections];
    }

    private function dto(array $preferences, bool $canEnable = true): array
    {
        return ['data' => [...$preferences, 'share_watched' => false, 'can_enable_sharing' => $canEnable]];
    }

    private function activity(User $user, string $kind, int $source): int
    {
        return DB::table('social_activities')->insertGetId(['user_id' => $user->id, 'kind' => $kind, 'source_id' => $source]);
    }

    public function test_missing_settings_return_exact_private_defaults_without_creating_rows(): void
    {
        $existing = User::factory()->create();
        $new = User::factory()->create();
        foreach ([$existing, $new] as $user) {
            $this->app['auth']->forgetGuards();
            $this->actingAs($user, 'web')->get(self::URL)->assertOk()->assertExactJson($this->dto($this->preferences()))
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->assertDatabaseCount('user_activity_settings', 0);
        $this->assertDatabaseCount('social_activities', 0);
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
    public function test_all_combinations_are_independent_idempotent_and_create_no_activity(bool $reviews, bool $ratings, bool $collections): void
    {
        $user = User::factory()->create();
        $preferences = $this->preferences($reviews, $ratings, $collections);
        $this->actingAs($user, 'web');
        for ($i = 0; $i < 2; $i++) {
            $this->patchJson(self::URL, $preferences)->assertOk()->assertExactJson($this->dto($preferences))
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        $this->get(self::URL)->assertExactJson($this->dto($preferences));
        $this->assertDatabaseCount('user_activity_settings', 1);
        $this->assertSame($preferences, ActivityPrivacySetting::query()->sole()->only(array_keys($preferences)));
        $this->assertDatabaseCount('social_activities', 0);
    }

    public function test_partial_updates_preserve_omitted_fields_and_account_isolation(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->actingAs($a, 'web')->patchJson(self::URL, ['share_reviews' => true])->assertOk();
        $this->patchJson(self::URL, ['share_ratings' => true])->assertExactJson($this->dto($this->preferences(true, true)));
        $this->patchJson(self::URL, ['share_collections' => true])->assertExactJson($this->dto($this->preferences(true, true, true)));
        $this->app['auth']->forgetGuards();
        $this->actingAs($b, 'web')->get(self::URL)->assertExactJson($this->dto($this->preferences()));
        $this->patchJson(self::URL, ['share_collections' => true])->assertExactJson($this->dto($this->preferences(false, false, true)));
        $this->app['auth']->forgetGuards();
        $this->actingAs($a, 'web')->get(self::URL)->assertExactJson($this->dto($this->preferences(true, true, true)));
        $this->assertDatabaseCount('user_activity_settings', 2);
    }

    public static function invalidBodies(): array
    {
        return [['{}'], ['[]'], ['null'], ['true'], ['1'], ['"text"'], ['{'], [''],
            ['{"share_reviews":null}'], ['{"share_reviews":0}'], ['{"share_ratings":1}'],
            ['{"share_reviews":"true"}'], ['{"share_reviews":"false"}'], ['{"share_collections":[]}'],
            ['{"share_reviews":{}}'], ['{"user_id":1,"share_reviews":true}'],
            ['{"owner_id":1}'], ['{"occurred_at":"2026-11-27"}'], ['{"created_at":"2026-11-27"}'],
            ['{"unknown":false}'], ['{"share_reviews":true}', '?user_id=1'],
            ['{"share_reviews":true}', '?share_ratings=false'], ['{"share_reviews":true}', '', 'text/plain'],
            ['share_reviews=1', '', 'application/x-www-form-urlencoded']];
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_updates_are_atomic_and_never_coerced(string $body, string $query = '', string $type = 'application/json'): void
    {
        $user = User::factory()->create();
        $this->activity($user, 'review', 1);
        $this->actingAs($user, 'web')->call('PATCH', self::URL.$query, [], [], [], ['CONTENT_TYPE' => $type], $body)
            ->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('user_activity_settings', 0);
        $this->assertDatabaseCount('social_activities', 1);
    }

    public static function invalidReads(): array
    {
        return [['?user_id=1', ''], ['?page=1', ''], ['', '{}'], ['', '[]'], ['', ' ']];
    }

    #[DataProvider('invalidReads')]
    public function test_get_rejects_queries_and_any_body(string $query, string $body): void
    {
        $this->actingAs(User::factory()->create(), 'web')->call('GET', self::URL.$query, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
            ->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('user_activity_settings', 0);
    }

    public function test_guests_cannot_read_or_write(): void
    {
        $this->get(self::URL)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->patchJson(self::URL, ['share_reviews' => false])->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
    }

    public static function roles(): array
    {
        return [['user'], ['moderator'], ['admin']];
    }

    #[DataProvider('roles')]
    public function test_restricted_roles_can_withdraw_but_any_true_is_atomically_forbidden(string $role): void
    {
        $user = User::factory()->create(['role' => $role]);
        $this->actingAs($user, 'web')->patchJson(self::URL, $this->preferences(true, true, true))->assertOk();
        $id = $this->activity($user, 'review', 1);
        $user->forceFill(['account_status' => User::STATUS_RESTRICTED])->save();
        $this->get(self::URL)->assertOk()->assertExactJson($this->dto($this->preferences(true, true, true), false));
        $this->patchJson(self::URL, ['share_ratings' => true, 'share_reviews' => false])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED')
            ->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseHas('social_activities', ['id' => $id]);
        $this->assertTrue(ActivityPrivacySetting::query()->findOrFail($user->id)->share_reviews);
        $this->patchJson(self::URL, ['share_reviews' => false])->assertOk()->assertExactJson($this->dto($this->preferences(false, true, true), false));
        $this->patchJson(self::URL, ['share_reviews' => true])->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->assertDatabaseCount('social_activities', 0);
    }

    public static function deniedAccounts(): array
    {
        $cases = [];
        foreach (['user', 'moderator', 'admin'] as $role) {
            foreach (['banned', 'deactivated', 'unverified', 'pending'] as $state) {
                $cases[] = [$role, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('deniedAccounts')]
    public function test_ineligible_accounts_have_no_role_bypass_or_automatic_purge(string $role, string $state): void
    {
        $attributes = match ($state) {
            'unverified' => ['email_verified_at' => null], 'pending' => ['invitation_pending' => true],
            default => ['account_status' => $state],
        };
        $user = User::factory()->create(['role' => $role, ...$attributes]);
        $this->activity($user, 'review', 1);
        $this->actingAs($user, 'web');
        foreach (['GET', 'PATCH'] as $method) {
            $response = $method === 'GET' ? $this->get(self::URL) : $this->patchJson(self::URL, ['share_reviews' => false]);
            $response->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');
            if (in_array($state, ['banned', 'deactivated'], true)) {
                $response->assertJsonPath('code', 'ACCOUNT_'.strtoupper($state));
            }
        }
        $this->assertDatabaseCount('user_activity_settings', 0);
        $this->assertDatabaseCount('social_activities', 1);
    }

    public static function staleStates(): array
    {
        return [['restricted'], ['banned'], ['deactivated'], ['unverified'], ['pending']];
    }

    #[DataProvider('staleStates')]
    public function test_service_rechecks_current_actor_inside_transaction(string $state): void
    {
        $actor = User::factory()->create();
        DB::table('users')->where('id', $actor->id)->update(match ($state) {
            'unverified' => ['email_verified_at' => null], 'pending' => ['invitation_pending' => true],
            default => ['account_status' => $state],
        });
        try {
            app(ActivityPrivacyService::class)->update($actor, ['share_reviews' => true]);
            $this->fail('A stale eligible actor must not authorize sharing.');
        } catch (HttpException|HttpResponseException $e) {
            $this->assertSame(403, $e instanceof HttpResponseException ? $e->getResponse()->getStatusCode() : $e->getStatusCode());
        }
        $this->assertDatabaseCount('user_activity_settings', 0);
        if ($state === 'restricted') {
            $this->assertFalse(app(ActivityPrivacyService::class)->read($actor)['can_enable_sharing']);
        } else {
            $this->expectException($state === 'banned' || $state === 'deactivated' ? HttpResponseException::class : HttpException::class);
            app(ActivityPrivacyService::class)->read($actor);
        }
    }

    public function test_purge_is_actor_and_category_scoped_and_never_recreates_history(): void
    {
        $actor = User::factory()->create();
        $other = User::factory()->create();
        $review = DB::table('reviews')->insertGetId(['user_id' => $actor->id, 'tmdb_id' => 550, 'body' => 'Preserved review']);
        $rating = DB::table('movie_ratings')->insertGetId(['user_id' => $actor->id, 'tmdb_id' => 550, 'rating' => 4]);
        $collection = $actor->collections()->create(['name' => 'Preserved public collection', 'visibility' => 'public']);
        $collection->movies()->create(['tmdb_id' => 550]);
        DB::table('administrative_actions')->insert(['actor_id' => $other->id, 'action' => 'review.hide', 'target_type' => 'review', 'target_id' => $review, 'created_at' => now()]);
        DB::table('reports')->insert(['reporter_id' => $other->id, 'target_type' => 'review', 'target_id' => $review, 'reason' => 'other']);
        $this->activity($actor, 'review', $review);
        $this->activity($actor, 'rating', $rating);
        $this->activity($actor, 'collection', $collection->id);
        $otherActivity = $this->activity($other, 'review', $review + 100);
        $sourceTables = ['reviews', 'movie_ratings', 'collections', 'collection_movies', 'administrative_actions', 'reports'];
        $before = [];
        foreach ($sourceTables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        $this->actingAs($actor, 'web')->patchJson(self::URL, $this->preferences(true, true, true))->assertOk();
        $this->patchJson(self::URL, ['share_reviews' => false])->assertOk();
        $this->assertDatabaseMissing('social_activities', ['user_id' => $actor->id, 'kind' => 'review']);
        $this->assertDatabaseHas('social_activities', ['user_id' => $actor->id, 'kind' => 'rating']);
        $this->assertDatabaseHas('social_activities', ['user_id' => $actor->id, 'kind' => 'collection']);
        // Explicit false purges residual rows even when the stored preference is already false.
        $this->activity($actor, 'review', $review);
        $this->patchJson(self::URL, ['share_reviews' => false])->assertOk();
        $this->patchJson(self::URL, ['share_reviews' => true])->assertOk();
        $this->assertDatabaseMissing('social_activities', ['user_id' => $actor->id, 'kind' => 'review']);
        $this->patchJson(self::URL, ['share_ratings' => false, 'share_collections' => false])->assertOk();
        $this->assertDatabaseCount('social_activities', 1);
        $this->assertDatabaseHas('social_activities', ['id' => $otherActivity]);
        foreach ($sourceTables as $table) {
            $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->toJson(), $table.' must be untouched');
        }
    }

    public static function failurePoints(): array
    {
        return [['update'], ['delete'], ['insert']];
    }

    #[DataProvider('failurePoints')]
    public function test_failures_after_settings_write_or_purge_roll_back_both(string $point): void
    {
        $user = User::factory()->create();
        if ($point !== 'insert') {
            app(ActivityPrivacyService::class)->update($user, ['share_reviews' => true]);
        }
        $id = $this->activity($user, 'review', 1);
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $point): void {
            $table = $point === 'delete' ? 'social_activities' : 'user_activity_settings';
            if ($armed && str_starts_with(strtolower($query->sql), $point) && str_contains($query->sql, $table)) {
                $armed = false;
                throw new \RuntimeException('Private SQL diagnostic must never reach the response');
            }
        });
        $this->actingAs($user, 'web')->patchJson(self::URL, ['share_reviews' => false])->assertStatus(500)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
        $this->assertFalse($armed, 'The fault must occur after the actual SQL write.');
        $this->assertDatabaseHas('social_activities', ['id' => $id]);
        if ($point === 'insert') {
            $this->assertDatabaseCount('user_activity_settings', 0);
        } else {
            $this->assertTrue(ActivityPrivacySetting::query()->findOrFail($user->id)->share_reviews);
        }
    }

    public function test_settings_read_is_bounded_and_fresh_without_provider_requests(): void
    {
        $user = User::factory()->create();
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->assertSame($this->dto($this->preferences())['data'], app(ActivityPrivacyService::class)->read($user));
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertLessThanOrEqual(2, count($queries));
        $this->assertDatabaseCount('user_activity_settings', 0);
    }

    public function test_csrf_is_required_and_valid_token_allows_patch(): void
    {
        $this->app->instance('env', 'local');
        $this->actingAs(User::factory()->create(), 'web')->patchJson(self::URL, ['share_reviews' => false])->assertStatus(419)
            ->assertExactJson(['message' => 'CSRF token mismatch.'])->assertHeader('Cache-Control', 'no-store, private');
        $csrf = $this->get('/sanctum/csrf-cookie')->getCookie('XSRF-TOKEN', false)->getValue();
        $this->withHeader('X-XSRF-TOKEN', $csrf)->patchJson(self::URL, ['share_reviews' => false])->assertOk();
    }

    public function test_throttles_share_existing_library_buckets_and_preserve_retry_after(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        for ($i = 0; $i < 60; $i++) {
            $this->delete('/api/v1/me/watchlist/1')->assertNoContent();
        }
        $this->patchJson(self::URL, ['share_reviews' => false])->assertTooManyRequests()->assertHeader('Retry-After')
            ->assertHeader('Cache-Control', 'no-store, private')->assertExactJson(['message' => 'Too many requests.']);
        for ($i = 0; $i < 120; $i++) {
            $this->get('/api/v1/me/access')->assertOk();
        }
        $this->get(self::URL)->assertTooManyRequests()->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store, private');
        $this->assertDatabaseCount('user_activity_settings', 0);
    }

    public function test_unexpected_read_errors_are_sanitized_without_accept_header(): void
    {
        $this->mock(ActivityPrivacyService::class)->shouldReceive('read')->andThrow(new \RuntimeException('Private diagnostic'));
        $this->actingAs(User::factory()->create(), 'web')->get(self::URL)->assertStatus(500)
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
    }
}

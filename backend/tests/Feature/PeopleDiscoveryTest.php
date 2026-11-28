<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\FollowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PeopleDiscoveryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/me/people';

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

    public function test_guests_cannot_enumerate_members(): void
    {
        $this->get(self::URL)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_actual_driver_matches_the_requested_disposable_test_engine(): void
    {
        $expected = getenv('VYBE_TEST_EXPECTED_DRIVER') ?: env('DB_CONNECTION', 'sqlite');
        $this->assertSame($expected, DB::connection()->getPdo()->getAttribute(\PDO::ATTR_DRIVER_NAME));
        if (in_array($expected, ['pgsql', 'mysql'])) {
            $actual = DB::selectOne($expected === 'pgsql' ? 'SELECT current_database() AS name' : 'SELECT DATABASE() AS name');
            $this->assertSame(config('database.connections.'.$expected.'.database'), $actual->name);
            $this->assertStringEndsWith('_test', $actual->name);
        }
    }

    public static function viewers(): array
    {
        $cases = [];
        foreach (['user', 'moderator', 'admin'] as $role) {
            foreach (['active', 'restricted', 'banned', 'deactivated', 'unverified', 'pending'] as $state) {
                $cases[$role.' '.$state] = [$role, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('viewers')]
    public function test_current_viewer_permissions_have_no_role_bypass(string $role, string $state): void
    {
        $viewer = User::factory()->create(['role' => $role]);
        $target = User::factory()->create();
        $attributes = match ($state) {
            'unverified' => ['email_verified_at' => null], 'pending' => ['invitation_pending' => true], default => ['account_status' => $state],
        };
        DB::table('users')->where('id', $viewer->id)->update($attributes);
        $response = $this->actingAs($viewer, 'web')->get(self::URL)->assertHeader('Cache-Control', 'no-store, private');
        if (! in_array($state, ['active', 'restricted'])) {
            $response->assertForbidden();

            return;
        }
        $response->assertOk()->assertJsonPath('data.0.member.id', $target->id)
            ->assertJsonPath('data.0.relationship.can_follow', $state === 'active')->assertJsonPath('data.0.relationship.can_unfollow', false);
        DB::table('user_follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $target->id]);
        $this->get(self::URL)->assertOk()->assertJsonPath('data.0.relationship.is_following', true)
            ->assertJsonPath('data.0.relationship.can_follow', false)->assertJsonPath('data.0.relationship.can_unfollow', true);
    }

    public function test_exact_projection_excludes_self_ineligible_members_and_filters_totals(): void
    {
        $viewer = User::factory()->create();
        $active = User::factory()->create(['username' => 'film_active']);
        $restricted = User::factory()->create(['username' => 'film_restricted', 'account_status' => 'restricted']);
        foreach ([['account_status' => 'banned'], ['account_status' => 'deactivated'], ['email_verified_at' => null], ['invitation_pending' => true]] as $attributes) {
            User::factory()->create($attributes);
        }
        DB::table('user_follows')->insert(['follower_id' => $viewer->id, 'followed_id' => $active->id]);
        $response = $this->actingAs($viewer, 'web')->get(self::URL.'?per_page=1')->assertOk()
            ->assertJsonPath('meta.total_results', 2)->assertJsonPath('meta.total_pages', 2)->assertJsonPath('data.0.member.id', $restricted->id);
        $this->assertSame(['data', 'meta'], array_keys($response->json()));
        $this->assertSame(['member', 'relationship'], array_keys($response->json('data.0')));
        $this->assertSame(['id', 'username', 'avatar_url'], array_keys($response->json('data.0.member')));
        $this->assertSame(['target_id', 'is_following', 'can_follow', 'can_unfollow'], array_keys($response->json('data.0.relationship')));
        $this->get(self::URL.'?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.member.id', $active->id)
            ->assertJsonPath('data.0.relationship.is_following', true)->assertJsonPath('meta.total_results', 2);
    }

    public function test_search_is_normalized_literal_prefix_only_and_never_email(): void
    {
        $viewer = User::factory()->create();
        $one = User::factory()->create(['username' => 'film_fan']);
        User::factory()->create(['username' => 'filmxfan']);
        User::factory()->create(['username' => 'other_film_fan']);
        User::factory()->create(['username' => 'othermember', 'email' => 'film_fan@example.test']);
        $this->actingAs($viewer, 'web')->get(self::URL.'?q=%20FILM_F%20')->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.member.id', $one->id)->assertJsonPath('meta.total_results', 1);
        $this->get(self::URL.'?q=notfound')->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total_pages', 0);
        $this->get(self::URL.'?q='.urlencode($viewer->username))->assertOk()->assertJsonPath('data', []);
    }

    public static function invalidQueries(): array
    {
        return array_map(fn ($query) => [$query], ['q=', 'q=%20', 'q=x', 'q='.str_repeat('a', 31), 'q=%25', 'q=ab%25', 'q=foo%40bar.test',
            'q=ab-cd', 'q=ab.cd', 'q=%C3%A9%C3%A9', 'q[]=ab', 'page=0', 'page=10001', 'page=1.5', 'page[]=1',
            'per_page=0', 'per_page=51', 'per_page[]=20', 'owner_id=1', 'kind=review']);
    }

    #[DataProvider('invalidQueries')]
    public function test_invalid_query_is_rejected(string $query): void
    {
        $this->actingAs(User::factory()->create(), 'web')->get(self::URL.'?'.$query)->assertUnprocessable()
            ->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_get_bodies_are_rejected(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        foreach (['{}', '[]', '{"q":"film"}', ' '] as $body) {
            $this->call('GET', self::URL, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)->assertUnprocessable();
        }
    }

    public function test_empty_and_maximum_pages_have_constant_query_budget_without_lazy_loading(): void
    {
        $viewer = User::factory()->create();
        DB::enableQueryLog();
        app(FollowService::class)->discover($viewer, null, 1, 50);
        $this->assertCount(2, DB::getQueryLog()); // Current viewer plus count; no row query for total zero.
        DB::disableQueryLog();
        User::factory()->count(51)->create();
        foreach ([1, 20, 50] as $size) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $result = app(FollowService::class)->discover($viewer, null, 1, $size);
            $this->assertCount(3, DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertCount($size, $result['entries']);
            $this->assertSame(51, $result['meta']['total_results']);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($viewer, 'web')->get(self::URL.'?per_page=50')->assertOk()->assertJsonCount(50, 'data');
        $this->assertCount(4, DB::getQueryLog()); // Middleware fresh actor + three domain reads; resource has no lazy loads.
        DB::disableQueryLog();
        $this->get(self::URL.'?per_page=50&page=2')->assertOk()->assertJsonCount(1, 'data');
        $this->get(self::URL.'?page=10000')->assertOk()->assertJsonPath('data', []);
    }

    public function test_service_rechecks_stale_viewer_and_capabilities(): void
    {
        $viewer = User::factory()->create();
        User::factory()->create();
        DB::table('users')->where('id', $viewer->id)->update(['account_status' => 'restricted']);
        $this->assertFalse(app(FollowService::class)->discover($viewer, null, 1, 20)['entries']->first()->relationship['can_follow']);
        DB::table('users')->where('id', $viewer->id)->update(['account_status' => 'banned']);
        $this->expectException(HttpResponseException::class);
        app(FollowService::class)->discover($viewer, null, 1, 20);
    }

    public function test_read_throttle_and_unexpected_errors_are_safe(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        for ($i = 0; $i < 120; $i++) {
            $this->get('/api/v1/me/access')->assertOk();
        }
        $this->get(self::URL)->assertTooManyRequests()->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Too many requests.']);
    }

    public function test_unexpected_directory_error_is_sanitized_without_accept_header(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $this->mock(FollowService::class)->shouldReceive('discover')->andThrow(new \RuntimeException('Private diagnostic'));
        $this->get(self::URL)->assertStatus(500)->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR'])
            ->assertHeader('Cache-Control', 'no-store, private');
    }
}

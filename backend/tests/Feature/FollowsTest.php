<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserFollow;
use App\Services\FollowService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class FollowsTest extends TestCase
{
    use RefreshDatabase;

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

    private function edge(User $from, User $to, string $created = '2026-01-01 00:00:00'): int
    {
        return DB::table('user_follows')->insertGetId(['follower_id' => $from->id, 'followed_id' => $to->id, 'created_at' => $created]);
    }

    private function url(User|int $target, bool $private = false, string $suffix = 'follow-counts'): string
    {
        $id = $target instanceof User ? $target->id : $target;

        return $private ? '/api/v1/me/following/'.$id : '/api/v1/users/'.$id.'/'.$suffix;
    }

    private function state(User $target, bool $following, bool $canFollow, bool $canUnfollow): array
    {
        return ['data' => ['target_id' => $target->id, 'is_following' => $following,
            'can_follow' => $canFollow, 'can_unfollow' => $canUnfollow]];
    }

    public function test_follow_is_idempotent_unfollow_refollow_and_opposite_direction_are_independent(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();
        $url = $this->url($target, true);
        $this->actingAs($actor, 'web')->get($url)->assertOk()->assertExactJson($this->state($target, false, true, false));
        $this->put($url)->assertOk()->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson($this->state($target, true, false, true));
        $edge = UserFollow::query()->sole();
        $edge->created_at = '2020-01-01 00:00:00';
        $edge->save();
        $this->put($url)->assertOk()->assertExactJson($this->state($target, true, false, true));
        $this->assertDatabaseCount('user_follows', 1);
        $this->assertSame($edge->created_at->toDateTimeString(), $edge->fresh()->created_at->toDateTimeString());
        // Request guards persist between simulated HTTP requests in the test application.
        $this->app['auth']->forgetGuards();
        $this->actingAs($target, 'web')->put($this->url($actor, true))->assertOk();
        $this->app['auth']->forgetGuards();
        $this->actingAs($actor, 'web')->delete($url)->assertNoContent()->assertHeader('Cache-Control', 'no-store, private');
        $this->delete($url)->assertNoContent();
        $this->assertDatabaseHas('user_follows', ['follower_id' => $target->id, 'followed_id' => $actor->id]);
        $this->put($url)->assertOk();
        $this->assertGreaterThan($edge->id, UserFollow::query()->where('follower_id', $actor->id)->sole()->id);
        $this->get($this->url($target))->assertExactJson(['data' => ['followers_count' => 1, 'following_count' => 1]]);
    }

    public function test_self_relationship_is_false_and_both_mutations_are_rejected(): void
    {
        $actor = User::factory()->create();
        $url = $this->url($actor, true);
        $this->actingAs($actor, 'web')->get($url)->assertOk()->assertExactJson($this->state($actor, false, false, false));
        $this->put($url)->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->delete($url)->assertUnprocessable()->assertJsonValidationErrors('id');
        $this->assertDatabaseCount('user_follows', 0);
    }

    public function test_guests_can_read_graph_but_cannot_read_or_mutate_viewer_state(): void
    {
        $target = User::factory()->create();
        foreach (['follow-counts', 'followers', 'following'] as $suffix) {
            $this->get($this->url($target, false, $suffix))->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        }
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $this->call($method, $this->url($target, true))->assertUnauthorized()->assertHeader('Content-Type', 'application/json')
                ->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public static function roles(): array
    {
        return [['user'], ['moderator'], ['admin']];
    }

    #[DataProvider('roles')]
    public function test_restricted_actor_cannot_put_even_redundantly_but_can_unfollow_without_role_bypass(string $role): void
    {
        $actor = User::factory()->create(['account_status' => 'restricted', 'role' => $role]);
        $target = User::factory()->create(['account_status' => 'restricted']);
        $url = $this->url($target, true);
        $this->actingAs($actor, 'web')->get($url)->assertExactJson($this->state($target, false, false, false));
        $this->put($url)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->edge($actor, $target);
        $this->get($url)->assertExactJson($this->state($target, true, false, true));
        $this->put($url)->assertForbidden()->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->delete($url)->assertNoContent();
        $this->assertDatabaseCount('user_follows', 0);
    }

    public static function ineligible(): array
    {
        return [[['account_status' => 'banned']], [['account_status' => 'deactivated']],
            [['email_verified_at' => null]], [['invitation_pending' => true]]];
    }

    #[DataProvider('ineligible')]
    public function test_ineligible_actors_are_denied_before_target_disclosure(array $attributes): void
    {
        $actor = User::factory()->create($attributes + ['role' => 'admin']);
        $target = User::factory()->create();
        $this->edge($actor, $target);
        $this->actingAs($actor, 'web');
        foreach (['GET', 'PUT', 'DELETE'] as $method) {
            $response = $this->call($method, $this->url($target, true))->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');
            if (isset($attributes['account_status'])) {
                $response->assertJsonPath('code', $attributes['account_status'] === 'banned' ? 'ACCOUNT_BANNED' : 'ACCOUNT_DEACTIVATED');
            }
        }
        $this->assertDatabaseCount('user_follows', 1);
    }

    #[DataProvider('ineligible')]
    public function test_unavailable_targets_are_indistinguishable_and_unfollow_allows_hidden_cleanup(array $attributes): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create($attributes);
        $this->edge($actor, $target);
        $this->actingAs($actor, 'web');
        foreach ([$target->id, 2147483647] as $id) {
            foreach (['follow-counts', 'followers', 'following'] as $suffix) {
                $this->get($this->url($id, false, $suffix))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            }
            $this->get($this->url($id, true))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            $this->put($this->url($id, true))->assertNotFound()->assertExactJson(['message' => 'Not found.']);
            $this->delete($this->url($id, true))->assertNoContent();
        }
        $this->assertDatabaseCount('user_follows', 0);
    }

    public function test_eligible_restricted_targets_receive_follows_and_public_identity_contract_stays_unchanged(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create(['account_status' => 'restricted', 'bio' => 'Private biography', 'firebase_uid' => 'private-fixture']);
        $this->actingAs($actor, 'web')->put($this->url($target, true))->assertOk();
        $expected = ['id' => $target->id, 'username' => $target->username, 'avatar_url' => null];
        $this->get('/api/v1/users/'.$target->id)->assertExactJson(['data' => $expected]);
        $this->get($this->url($actor, false, 'following'))->assertExactJson(['data' => [$expected],
            'meta' => ['page' => 1, 'per_page' => 20, 'total_pages' => 1, 'total_results' => 1]]);
        $this->get('/api/v1/me/collections/'.$target->collections()->first()->id)->assertNotFound();
    }

    public function test_counts_lists_and_totals_hide_ineligible_counterparts_and_restore_retained_edges(): void
    {
        $subject = User::factory()->create();
        $eligible = [User::factory()->create(), User::factory()->create(['account_status' => 'restricted'])];
        foreach ([...$eligible, ...array_map(fn ($row) => User::factory()->create($row[0]), self::ineligible())] as $counterpart) {
            $this->edge($subject, $counterpart);
            $this->edge($counterpart, $subject);
        }
        foreach (['followers', 'following'] as $direction) {
            $this->get($this->url($subject, false, $direction).'?per_page=1')->assertJsonCount(1, 'data')
                ->assertJsonPath('meta.total_results', 2)->assertJsonPath('meta.total_pages', 2);
        }
        $this->get($this->url($subject))->assertExactJson(['data' => ['followers_count' => 2, 'following_count' => 2]]);
        $eligible[0]->forceFill(['account_status' => 'deactivated'])->save();
        $this->get($this->url($subject))->assertJsonPath('data.followers_count', 1)->assertJsonPath('data.following_count', 1);
        $eligible[0]->forceFill(['account_status' => 'active'])->save();
        $this->get($this->url($subject))->assertJsonPath('data.followers_count', 2)->assertJsonPath('data.following_count', 2);
        $this->assertDatabaseCount('user_follows', 12);
    }

    public function test_pagination_ties_boundaries_empty_and_out_of_range_with_constant_query_budget(): void
    {
        $subject = User::factory()->create();
        $peers = User::factory()->count(51)->create();
        foreach ($peers as $peer) {
            $this->edge($subject, $peer);
            $this->edge($peer, $subject);
        }
        foreach (['followers', 'following'] as $direction) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $this->get($this->url($subject, false, $direction).'?per_page=50')->assertOk()->assertJsonCount(50, 'data')
                ->assertJsonPath('data.0.id', $peers->last()->id)->assertJsonPath('meta.total_results', 51)->assertJsonPath('meta.total_pages', 2);
            $this->assertLessThanOrEqual(3, count(DB::getQueryLog()));
            DB::disableQueryLog();
            $this->get($this->url($subject, false, $direction).'?page=2&per_page=50')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $peers->first()->id);
            $this->get($this->url($subject, false, $direction).'?page=10000')->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 51);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->get($this->url($subject))->assertJsonPath('data.followers_count', 51);
        $this->assertLessThanOrEqual(3, count(DB::getQueryLog()));
        DB::disableQueryLog();
        $empty = User::factory()->create();
        $this->get($this->url($empty, false, 'followers'))->assertJsonPath('data', [])->assertJsonPath('meta.total_pages', 0);
        // Creation time takes precedence over edge IDs.
        DB::table('user_follows')->where('follower_id', $subject->id)->where('followed_id', $peers->first()->id)->update(['created_at' => '2026-02-01 00:00:00']);
        $this->get($this->url($subject, false, 'following'))->assertJsonPath('data.0.id', $peers->first()->id);
    }

    public static function invalidInputs(): array
    {
        return array_map(fn ($query) => [$query], ['page=0', 'page=10001', 'per_page=0', 'per_page=51', 'page[]=1', 'per_page[]=1',
            'sort=oldest', 'follower_id=1', 'user_id=1', 'id=1', 'search=film']);
    }

    #[DataProvider('invalidInputs')]
    public function test_list_rejects_invalid_or_unsupported_query_inputs(string $query): void
    {
        $target = User::factory()->create();
        $this->get($this->url($target, false, 'followers').'?'.$query)->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_all_routes_reject_invalid_ids_unknown_parameters_and_even_empty_json_bodies(): void
    {
        $actor = User::factory()->create();
        $this->actingAs($actor, 'web');
        $routes = [['GET', '/api/v1/users/%s/follow-counts'], ['GET', '/api/v1/users/%s/followers'], ['GET', '/api/v1/users/%s/following'],
            ['GET', '/api/v1/me/following/%s'], ['PUT', '/api/v1/me/following/%s'], ['DELETE', '/api/v1/me/following/%s']];
        foreach ($routes as [$method, $template]) {
            foreach (['0', '01', '-1', '2147483648'] as $id) {
                $this->call($method, sprintf($template, $id))->assertUnprocessable()->assertJsonValidationErrors('id');
            }
            $url = sprintf($template, $actor->id);
            $this->call($method, $url.'?follower_id=1')->assertUnprocessable();
            foreach (['{}', '[]', '{"follower_id":1}'] as $body) {
                $this->call($method, $url, [], [], [], ['CONTENT_TYPE' => 'application/json'], $body)
                    ->assertUnprocessable()->assertJsonValidationErrors('body')->assertHeader('Cache-Control', 'no-store, private');
            }
        }
        $this->assertDatabaseCount('user_follows', 0);
    }

    public static function staleActors(): array
    {
        return [...self::ineligible(), [['account_status' => 'restricted']]];
    }

    #[DataProvider('staleActors')]
    public function test_writes_recheck_stale_actor_state_inside_transaction(array $attributes): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();
        DB::table('users')->where('id', $actor->id)->update($attributes);
        try {
            app(FollowService::class)->change($actor, $target->id, true);
            $this->fail('Stale active actor must not follow.');
        } catch (HttpResponseException|HttpException $error) {
            $this->assertSame(403, $error instanceof HttpResponseException ? $error->getResponse()->getStatusCode() : $error->getStatusCode());
        }
        $this->assertDatabaseCount('user_follows', 0);
    }

    public function test_mutations_require_csrf_and_valid_token_allows_body_free_requests(): void
    {
        $actor = User::factory()->create();
        $target = User::factory()->create();
        $this->actingAs($actor, 'web');
        $this->app->instance('env', 'local');
        $url = $this->url($target, true);
        foreach (['PUT', 'DELETE'] as $method) {
            $this->call($method, $url)->assertStatus(419)->assertExactJson(['message' => 'CSRF token mismatch.'])
                ->assertHeader('Cache-Control', 'no-store, private');
        }
        $csrf = $this->get('/sanctum/csrf-cookie')->getCookie('XSRF-TOKEN', false)->getValue();
        $this->withHeader('X-XSRF-TOKEN', $csrf)->put($url)->assertOk();
        $this->delete($url)->assertNoContent();
    }

    public function test_read_and_write_throttles_are_shared_and_preserve_retry_after(): void
    {
        $actor = User::factory()->create();
        for ($i = 0; $i < 119; $i++) {
            $this->get('/api/v1/users/2147483647')->assertNotFound();
        }
        $this->get($this->url($actor))->assertOk();
        $this->get($this->url($actor, false, 'following'))->assertTooManyRequests()->assertHeader('Retry-After')->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($actor, 'web');
        for ($i = 0; $i < 60; $i++) {
            $this->delete('/api/v1/me/watchlist/1')->assertNoContent();
        }
        $this->delete($this->url(2147483647, true))->assertTooManyRequests()->assertHeader('Retry-After')
            ->assertExactJson(['message' => 'Too many requests.']);
        for ($i = 0; $i < 120; $i++) {
            $this->get($this->url($actor, true))->assertOk();
        }
        $this->get($this->url($actor, true))->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_errors_are_sanitized_without_accept_header(): void
    {
        $this->mock(FollowService::class)->shouldReceive('counts')->andThrow(new \RuntimeException('Private diagnostic'));
        $this->get('/api/v1/users/1/follow-counts')->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
    }
}

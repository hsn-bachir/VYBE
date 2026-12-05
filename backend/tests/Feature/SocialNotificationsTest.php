<?php

namespace Tests\Feature;

use App\Models\SocialNotification;
use App\Models\User;
use App\Services\FollowService;
use App\Services\SocialNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class SocialNotificationsTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/me/notifications';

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

    private function notification(User $recipient, ?User $actor = null): SocialNotification
    {
        return SocialNotification::create(['recipient_id' => $recipient->id, 'actor_id' => ($actor ?? User::factory()->create())->id, 'kind' => 'follow']);
    }

    public function test_follow_lifetime_policy_and_no_historical_backfill(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        DB::table('user_follows')->insert(['follower_id' => $b->id, 'followed_id' => $a->id]);
        $service = app(FollowService::class);
        $service->change($b, $a->id, true);
        $this->assertDatabaseCount('social_notifications', 0);
        $service->change($a, $b->id, true);
        $original = SocialNotification::sole();
        $this->assertNull($original->read_at);
        $this->actingAs($b, 'web')->patch(self::URL.'/'.$original->id.'/read')->assertNoContent();
        $original = $original->fresh()->getAttributes();
        $queries = [];
        DB::listen(function ($query) use (&$queries): void {
            $queries[] = $query->sql;
        });
        $service->change($a, $b->id, true);
        $this->assertCount(0, array_filter($queries, fn ($sql) => str_contains($sql, 'social_notifications')));
        $service->change($a, $b->id, false);
        $this->assertDatabaseCount('social_notifications', 1);
        $service->change($a, $b->id, true);
        $this->assertSame($original, SocialNotification::sole()->getAttributes());
    }

    public function test_outer_rollback_removes_follow_and_notification(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        try {
            DB::transaction(function () use ($a, $b): void {
                app(FollowService::class)->change($a, $b->id, true);
                throw new RuntimeException('test rollback');
            });
        } catch (RuntimeException) {
            $this->assertDatabaseCount('social_notifications', 0);
            $this->assertDatabaseCount('user_follows', 0);
        }
    }

    public function test_notification_failure_rolls_back_follow_and_is_sanitized(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->mock(SocialNotificationService::class)->shouldReceive('recordFollow')->once()->andThrow(new RuntimeException('private diagnostic'));
        $this->actingAs($a, 'web')->put('/api/v1/me/following/'.$b->id)->assertStatus(500)
            ->assertJsonPath('code', 'INTERNAL_ERROR')->assertDontSee('private diagnostic');
        $this->assertDatabaseCount('user_follows', 0);
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public function test_exact_identity_projection_and_precision_safe_pagination(): void
    {
        $recipient = User::factory()->create();
        $actor = User::factory()->create();
        $first = $this->notification($recipient, $actor);
        DB::table('social_notifications')->where('id', $first->id)->update(['id' => '9007199254740993']);
        $second = $this->notification($recipient);
        DB::table('social_notifications')->where('id', $second->id)->update(['id' => '9007199254740994']);
        $this->actingAs($recipient, 'web');
        $page = $this->get(self::URL.'?per_page=1')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['data', 'meta'], array_keys($page->json()));
        $this->assertSame(['id', 'kind', 'actor', 'created_at', 'read_at'], array_keys($page->json('data.0')));
        $this->assertSame(['id', 'username', 'avatar_url'], array_keys($page->json('data.0.actor')));
        $page->assertJsonPath('data.0.id', '9007199254740994')->assertJsonPath('meta.next_before_id', '9007199254740994');
        $this->get(self::URL.'?per_page=1&before_id=9007199254740994')->assertOk()
            ->assertJsonPath('data.0.id', '9007199254740993')->assertJsonPath('data.0.actor.username', $actor->username)
            ->assertJsonPath('meta.next_before_id', null)->assertJsonPath('meta.read_through_id', '9007199254740994');
        $this->get(self::URL.'/unread-count')->assertExactJson(['data' => ['unread_count' => 2, 'read_through_id' => '9007199254740994']]);
    }

    public static function ineligible(): array
    {
        return [['account_status', 'banned'], ['account_status', 'deactivated'], ['email_verified_at', null], ['invitation_pending', true]];
    }

    #[DataProvider('ineligible')]
    public function test_actor_hiding_restoration_and_read_eligibility(string $field, mixed $value): void
    {
        $recipient = User::factory()->create();
        $actor = User::factory()->create();
        $notification = $this->notification($recipient, $actor);
        $original = $actor->fresh()->getRawOriginal($field);
        DB::table('users')->where('id', $actor->id)->update([$field => $value]);
        $this->actingAs($recipient, 'web');
        $this->get(self::URL)->assertOk()->assertJsonCount(0, 'data')->assertJsonPath('meta.read_through_id', null);
        $this->get(self::URL.'/unread-count')->assertExactJson(['data' => ['unread_count' => 0, 'read_through_id' => null]]);
        $this->patch(self::URL.'/'.$notification->id.'/read')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $notification->id])->assertNoContent();
        $this->assertNull($notification->fresh()->read_at);
        DB::table('users')->where('id', $actor->id)->update([$field => $original]);
        $this->get(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 1);
        $this->patch(self::URL.'/'.$notification->id.'/read')->assertNoContent();
        $timestamp = $notification->fresh()->read_at;
        DB::table('users')->where('id', $actor->id)->update([$field => $value]);
        DB::table('users')->where('id', $actor->id)->update([$field => $original]);
        $this->get(self::URL)->assertJsonPath('data.0.id', (string) $notification->id);
        $this->assertSame($timestamp, $notification->fresh()->read_at);
    }

    #[DataProvider('ineligible')]
    public function test_ineligible_recipient_denied(string $field, mixed $value): void
    {
        $recipient = User::factory()->create();
        $n = $this->notification($recipient);
        DB::table('users')->where('id', $recipient->id)->update([$field => $value]);
        $this->actingAs($recipient->fresh(), 'web');
        $this->get(self::URL)->assertForbidden()->assertHeader('Cache-Control', 'no-store, private');
        $this->get(self::URL.'/unread-count')->assertForbidden();
        $this->patch(self::URL.'/'.$n->id.'/read')->assertForbidden();
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $n->id])->assertForbidden();
    }

    public function test_restricted_recipient_can_read_and_mark_but_cannot_follow(): void
    {
        $recipient = User::factory()->create(['account_status' => 'restricted']);
        $actor = User::factory()->create(['account_status' => 'restricted']);
        $n = $this->notification($recipient, $actor);
        $this->actingAs($recipient, 'web');
        $this->get(self::URL)->assertOk()->assertJsonCount(1, 'data');
        $this->get('/api/v1/me/access')->assertJsonPath('data.can_read_notifications', true);
        $this->patch(self::URL.'/'.$n->id.'/read')->assertNoContent();
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $n->id])->assertNoContent();
        $this->put('/api/v1/me/following/'.$actor->id)->assertForbidden();
    }

    public function test_guest_and_admin_cannot_read_another_recipient(): void
    {
        $recipient = User::factory()->create();
        $n = $this->notification($recipient);
        $this->get(self::URL)->assertUnauthorized()->assertHeader('Cache-Control', 'no-store, private');
        $this->patch(self::URL.'/'.$n->id.'/read')->assertUnauthorized();
        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin, 'web');
        $this->get(self::URL)->assertJsonCount(0, 'data');
        $this->patch(self::URL.'/'.$n->id.'/read')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->patch(self::URL.'/9223372036854775807/read')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $n->id])->assertNoContent();
        $this->assertNull($n->fresh()->read_at);
    }

    public function test_bulk_boundary_and_read_idempotence(): void
    {
        $recipient = User::factory()->create();
        $a = $this->notification($recipient);
        $this->actingAs($recipient, 'web');
        $boundary = $this->get(self::URL.'/unread-count')->json('data.read_through_id');
        $b = $this->notification($recipient);
        $this->patchJson(self::URL.'/read-all', ['through_id' => $boundary])->assertNoContent();
        $time = $a->fresh()->read_at;
        $this->assertNotNull($time);
        $this->assertNull($b->fresh()->read_at);
        $this->patch(self::URL.'/'.$a->id.'/read')->assertNoContent();
        $this->patchJson(self::URL.'/read-all', ['through_id' => $boundary])->assertNoContent();
        $this->assertSame($time, $a->fresh()->read_at);
        $this->get(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 1);
    }

    public static function badRequests(): array
    {
        return [['GET', '?before_id=01', null], ['GET', '?before_id=9223372036854775808', null],
            ['GET', '?before_id[]=1', null], ['GET', '?per_page[]=1', null], ['GET', '?per_page=51', null],
            ['GET', '?recipient_id=1', null], ['GET', '/unread-count?x=1', null],
            ['PATCH', '/01/read', null], ['PATCH', '/1/read?x=1', null], ['PATCH', '/1/read', []],
            ['PATCH', '/read-all', []], ['PATCH', '/read-all', ['through_id' => 1]],
            ['PATCH', '/read-all', ['through_id' => '1', 'recipient_id' => 2]],
            ['PATCH', '/read-all', ['through_id' => ['1']]], ['PATCH', '/read-all', ['through_id' => '1e2']]];
    }

    #[DataProvider('badRequests')]
    public function test_strict_validation(string $method, string $suffix, ?array $body): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        ($body === null ? $this->call($method, self::URL.$suffix) : $this->json($method, self::URL.$suffix, $body))
            ->assertUnprocessable()->assertHeader('Cache-Control', 'no-store, private');
    }

    public function test_pending_access_capability_is_false_without_exposing_pending_field(): void
    {
        $this->actingAs(User::factory()->create(['invitation_pending' => true]), 'web');
        $this->get('/api/v1/me/access')->assertOk()->assertExactJson(['data' => ['role' => 'user', 'account_status' => 'active', 'can_read_notifications' => false]]);
    }

    public function test_count_and_history_query_budgets(): void
    {
        $recipient = User::factory()->create();
        foreach (range(1, 3) as $_) {
            $this->notification($recipient);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        app(SocialNotificationService::class)->unread($recipient);
        $this->assertCount(2, DB::getQueryLog());
        DB::flushQueryLog();
        app(SocialNotificationService::class)->history($recipient, 20, null);
        $this->assertCount(3, DB::getQueryLog());
        $notification = DB::table('social_notifications')->where('recipient_id', $recipient->id)->first();
        DB::flushQueryLog();
        app(SocialNotificationService::class)->read($recipient, (string) $notification->id);
        $this->assertCount(3, DB::getQueryLog());
        DB::flushQueryLog();
        app(SocialNotificationService::class)->read($recipient, (string) $notification->id, true);
        $this->assertCount(2, DB::getQueryLog());
        $actor = User::factory()->create();
        DB::flushQueryLog();
        app(FollowService::class)->change($actor, $recipient->id, true);
        $notificationQueries = array_filter(DB::getQueryLog(), fn ($query) => str_contains($query['query'], 'social_notifications'));
        $this->assertCount(2, $notificationQueries);
        DB::disableQueryLog();
    }

    public function test_csrf_throttles_and_sanitized_failures(): void
    {
        $recipient = User::factory()->create();
        $n = $this->notification($recipient);
        $this->actingAs($recipient, 'web');
        $this->app->instance('env', 'local');
        $this->patch(self::URL.'/'.$n->id.'/read')->assertStatus(419)->assertExactJson(['message' => 'CSRF token mismatch.'])->assertHeader('Cache-Control', 'no-store, private');
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $n->id])->assertStatus(419);
        $csrf = $this->get('/sanctum/csrf-cookie')->getCookie('XSRF-TOKEN', false)->getValue();
        $this->withHeader('X-XSRF-TOKEN', $csrf)->patch(self::URL.'/'.$n->id.'/read')->assertNoContent();
        $this->app->instance('env', 'testing');
    }

    public function test_read_and_write_rate_limits_are_shared(): void
    {
        $recipient = User::factory()->create();
        $n = $this->notification($recipient);
        $this->actingAs($recipient, 'web');
        for ($i = 0; $i < 120; $i++) {
            $this->get(self::URL.'/unread-count')->assertOk();
        }
        $this->get(self::URL)->assertTooManyRequests()->assertHeader('Retry-After')->assertExactJson(['message' => 'Too many requests.']);
        for ($i = 0; $i < 60; $i++) {
            $this->patch(self::URL.'/'.$n->id.'/read')->assertNoContent();
        }
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $n->id])->assertTooManyRequests()->assertHeader('Retry-After');
    }

    public function test_unexpected_notification_errors_are_sanitized(): void
    {
        $this->actingAs(User::factory()->create(), 'web');
        $this->mock(SocialNotificationService::class)->shouldReceive('history')->andThrow(new RuntimeException('private diagnostic'));
        $this->get(self::URL)->assertStatus(500)->assertHeader('Cache-Control', 'no-store, private')
            ->assertExactJson(['message' => 'Unable to complete this request. Please try again.', 'code' => 'INTERNAL_ERROR']);
    }

    public function test_restoration_between_boundary_observation_and_bulk_read_uses_current_eligibility(): void
    {
        $recipient = User::factory()->create();
        $hiddenActor = User::factory()->create(['account_status' => 'banned']);
        $old = $this->notification($recipient, $hiddenActor);
        $latest = $this->notification($recipient);
        $boundary = app(SocialNotificationService::class)->unread($recipient)['read_through_id'];
        $this->assertSame((string) $latest->id, $boundary);
        DB::table('users')->where('id', $hiddenActor->id)->update(['account_status' => 'active']);
        app(SocialNotificationService::class)->read($recipient, $boundary, true);
        $this->assertNotNull($old->fresh()->read_at);
        $this->assertNotNull($latest->fresh()->read_at);
    }

    public function test_http_query_counts_and_representative_plans(): void
    {
        $recipient = User::factory()->create();
        $actors = User::factory()->count(300)->create();
        DB::table('social_notifications')->insert($actors->map(fn ($actor) => ['actor_id' => $actor->id, 'recipient_id' => $recipient->id, 'kind' => 'follow'])->all());
        $this->actingAs($recipient, 'web');
        DB::enableQueryLog();
        $counts = [];
        foreach (['count' => '/unread-count', 'history' => '?per_page=20'] as $name => $suffix) {
            DB::flushQueryLog();
            $this->get(self::URL.$suffix)->assertOk();
            $selects = array_values(array_filter(DB::getQueryLog(), fn ($query) => preg_match('/^select/i', $query['query'])));
            $counts[$name] = count($selects);
            $this->assertSame($name === 'count' ? 3 : 4, count($selects));
            $domain = $selects[array_key_last($selects)];
            $prefix = DB::getDriverName() === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ';
            $plan = DB::select($prefix.$domain['query'], $domain['bindings']);
            $this->assertNotEmpty($plan);
            fwrite(STDOUT, "\nnotification_plan ".DB::getDriverName()." $name ".json_encode($plan)."\n");
        }
        $id = (string) DB::table('social_notifications')->where('recipient_id', $recipient->id)->value('id');
        foreach (['read' => 4, 'read-all' => 3] as $action => $expected) {
            DB::flushQueryLog();
            ($action === 'read' ? $this->patch(self::URL.'/'.$id.'/read') : $this->patchJson(self::URL.'/read-all', ['through_id' => $id]))->assertNoContent();
            $counts[$action] = count(array_filter(DB::getQueryLog(), fn ($query) => preg_match('/^(select|update)/i', $query['query'])));
            $this->assertSame($expected, $counts[$action]);
        }
        DB::disableQueryLog();
        fwrite(STDOUT, 'notification_http_statements '.json_encode($counts)."\n");
    }
}

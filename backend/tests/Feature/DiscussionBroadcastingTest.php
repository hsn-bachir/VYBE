<?php

namespace Tests\Feature;

use App\Events\DiscussionMessageCreated;
use App\Events\DiscussionMessageHidden;
use App\Events\DiscussionRoomUpdated;
use App\Jobs\DeliverDiscussionBroadcast;
use App\Jobs\TerminateDiscussionRealtimeConnections;
use App\Models\DiscussionMessage;
use App\Models\DiscussionRealtimeRevocation;
use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Models\User;
use App\Services\DiscussionChannelAuthorizer;
use App\Services\DiscussionModerationService;
use App\Services\DiscussionRealtime;
use App\Services\DiscussionRealtimeDeliveryGate;
use App\Services\DiscussionRoomService;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Database\DatabaseTransactionsManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Pusher\Pusher;
use Tests\TestCase;

class DiscussionBroadcastingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'discussions.realtime.enabled' => true,
            'discussions.realtime.queue_connection' => 'database',
            'discussions.realtime.queue' => 'broadcasts',
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.app_id' => 'local-test-app',
            'broadcasting.connections.reverb.key' => 'local-test-key',
            'broadcasting.connections.reverb.secret' => 'local-test-secret',
            'broadcasting.connections.reverb.options.host' => '127.0.0.1',
        ]);
        // The application booted with PHPUnit's null broadcaster. Register the
        // same production channel contract on the test's Reverb broadcaster.
        require base_path('routes/channels.php');
    }

    /** @return array{0: User, 1: DiscussionRoom, 2: DiscussionRoomMember} */
    private function member(array $userAttributes = []): array
    {
        $user = User::factory()->create($userAttributes);
        $room = DiscussionRoom::query()->create(['tmdb_id' => 27205, 'created_by' => $user->id]);
        $membership = DiscussionRoomMember::query()->create([
            'discussion_room_id' => $room->id,
            'user_id' => $user->id,
            'status' => DiscussionRoomMember::STATUS_ACTIVE,
            'joined_at' => now(),
        ]);

        return [$user, $room, $membership];
    }

    private function signIn(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function useProductionTransactionManager(): void
    {
        $manager = new DatabaseTransactionsManager;
        DB::connection()->setTransactionManager($manager);
        app()->instance('db.transactions', $manager);
    }

    public function test_presence_auth_accepts_cors_preflight_only_from_the_spa_origin(): void
    {
        config(['cors.allowed_origins' => ['http://localhost:5173']]);
        $headers = ['Access-Control-Request-Method' => 'POST', 'Access-Control-Request-Headers' => 'Content-Type, X-XSRF-TOKEN'];
        $this->options('/broadcasting/auth', [], $headers + ['Origin' => 'http://localhost:5173'])
            ->assertNoContent()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
        $untrusted = $this->options('/broadcasting/auth', [], $headers + ['Origin' => 'https://other.example.test']);
        $this->assertNotSame('https://other.example.test', $untrusted->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_presence_channel_route_is_registered_and_authorizes_only_safe_current_members(): void
    {
        [$member, $room, $membership] = $this->member();
        $payload = ['socket_id' => '123.456', 'channel_name' => "presence-discussion.room.{$room->id}"];

        $this->postJson('/broadcasting/auth', $payload)->assertUnauthorized();
        $this->signIn($member);
        $authorized = $this->postJson('/broadcasting/auth', $payload);
        $this->assertSame(200, $authorized->status(), $authorized->getContent());
        $authentication = $authorized->getOriginalContent();
        $this->assertIsArray($authentication);
        $this->assertArrayHasKey('channel_data', $authentication);
        $this->assertStringContainsString($member->username, $authentication['channel_data']);
        $this->assertStringNotContainsString($member->email, $authentication['channel_data']);

        $membership->update(['status' => DiscussionRoomMember::STATUS_MUTED]);
        $this->postJson('/broadcasting/auth', $payload)->assertOk();
        $membership->update(['status' => DiscussionRoomMember::STATUS_BANNED]);
        $this->postJson('/broadcasting/auth', $payload)->assertForbidden();

        $outsider = User::factory()->create();
        $this->signIn($outsider);
        $this->postJson('/broadcasting/auth', $payload)->assertForbidden();

        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $this->signIn($moderator);
        $this->postJson('/broadcasting/auth', $payload)->assertOk();
        $moderator->forceFill(['account_status' => User::STATUS_RESTRICTED])->save();
        $this->postJson('/broadcasting/auth', $payload)->assertForbidden();
    }

    public function test_channel_authorizer_reloads_verification_account_and_membership_state(): void
    {
        [$member, $room, $membership] = $this->member();
        $authorizer = app(DiscussionChannelAuthorizer::class);

        $projection = $authorizer->authorize($member, $room->id);
        $this->assertSame(['id', 'username', 'avatar_url'], array_keys($projection));
        $this->assertSame($member->id, $projection['id']);

        $member->forceFill(['email_verified_at' => null])->save();
        $this->assertFalse($authorizer->authorize($member, $room->id));
        $member->forceFill(['email_verified_at' => now(), 'account_status' => User::STATUS_DEACTIVATED])->save();
        $this->assertFalse($authorizer->authorize($member, $room->id));
        $member->forceFill(['account_status' => User::STATUS_ACTIVE])->save();
        $membership->update(['left_at' => now()]);
        $this->assertFalse($authorizer->authorize($member, $room->id));
        $this->assertFalse($authorizer->authorize($member, 999_999));
    }

    public function test_message_broadcast_is_queued_only_after_commit_and_nonce_replay_is_not_duplicated(): void
    {
        Queue::fake();
        [$member, $room] = $this->member();
        $nonce = (string) Str::uuid();

        // End RefreshDatabase's outer test transaction so this test can observe
        // the real outer-transaction commit boundary below.
        DB::commit();
        $this->useProductionTransactionManager();

        DB::beginTransaction();
        try {
            [$message, $replay] = app(DiscussionRoomService::class)->send($member, $room->id, 'Hello room', $nonce);
            $this->assertFalse($replay);
            Queue::assertPushed(DeliverDiscussionBroadcast::class, function (DeliverDiscussionBroadcast $job): bool {
                return $job instanceof ShouldQueueAfterCommit;
            });
            DB::commit();
        } catch (\Throwable $exception) {
            DB::rollBack();
            throw $exception;
        }

        Queue::assertPushedOn('broadcasts', DeliverDiscussionBroadcast::class, function (DeliverDiscussionBroadcast $job) use ($message): bool {
            return $job->event instanceof DiscussionMessageCreated
                && $job->event->broadcastWith()['id'] === $message->id
                && $job->connection === 'database';
        });

        app(DiscussionRoomService::class)->send($member, $room->id, 'Hello room', $nonce);
        Queue::assertPushed(DeliverDiscussionBroadcast::class, 1);
        $this->assertDatabaseCount('discussion_messages', 1);
    }

    public function test_event_contracts_are_presence_scoped_after_commit_and_contain_only_safe_fields(): void
    {
        [$member, $room] = $this->member();
        $message = DiscussionMessage::query()->create([
            'discussion_room_id' => $room->id,
            'user_id' => $member->id,
            'body' => 'Visible text',
            'client_nonce' => (string) Str::uuid(),
            'visibility' => DiscussionMessage::VISIBILITY_VISIBLE,
        ])->load('author:id,username,avatar_url');

        $events = [new DiscussionMessageCreated($room->id, [
            'id' => $message->id,
            'room_id' => $room->id,
            'visibility' => 'visible',
            'body' => $message->body,
            'client_nonce' => $message->client_nonce,
            'author' => ['id' => $member->id, 'username' => $member->username, 'avatar_url' => null],
            'created_at' => $message->created_at?->toISOString(),
        ])];
        $message->update(['visibility' => DiscussionMessage::VISIBILITY_HIDDEN, 'hidden_at' => now()]);
        $events[] = new DiscussionMessageHidden($room->id, [
            'room_id' => $room->id,
            'message_id' => $message->id,
            'hidden_at' => $message->hidden_at?->toISOString(),
        ]);
        $room->update(['status' => DiscussionRoom::STATUS_CLOSED]);
        $events[] = new DiscussionRoomUpdated($room->id, [
            'room_id' => $room->id,
            'status' => $room->status,
            'updated_at' => $room->updated_at?->toISOString(),
        ]);
        $this->assertCount(3, $events);
        foreach ($events as $event) {
            $this->assertSame("presence-discussion.room.{$room->id}", $event->broadcastOn()[0]->name);
            $encoded = json_encode($event->broadcastWith(), JSON_THROW_ON_ERROR);
            $this->assertStringNotContainsString('email', $encoded);
            $this->assertStringNotContainsString('firebase', $encoded);
            $this->assertStringNotContainsString('secret', $encoded);

            if ($event instanceof DiscussionMessageHidden) {
                $this->assertSame(['room_id', 'message_id', 'hidden_at'], array_keys($event->broadcastWith()));
                $this->assertStringNotContainsString('Visible text', $encoded);
            }
        }

        $names = array_map(fn ($event): string => $event->broadcastAs(), $events);
        $this->assertEqualsCanonicalizing([
            'discussion.message.created', 'discussion.message.hidden', 'discussion.room.updated',
        ], $names);
    }

    public function test_broadcast_queue_failure_does_not_lose_the_persisted_message(): void
    {
        [$member, $room] = $this->member();
        DB::commit();
        $this->useProductionTransactionManager();
        config(['discussions.realtime.queue_connection' => 'missing-queue-connection']);

        [$message, $replay] = app(DiscussionRoomService::class)->send(
            $member,
            $room->id,
            'Persist even when realtime is unavailable',
            (string) Str::uuid(),
        );

        $this->assertFalse($replay);
        $this->assertDatabaseHas('discussion_messages', ['id' => $message->id]);
    }

    public function test_realtime_metadata_never_claims_a_live_browser_connection(): void
    {
        [$member, $room] = $this->member();
        $this->signIn($member);

        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertOk()
            ->assertJsonPath('data.realtime.configured', true)
            ->assertJsonPath('data.realtime.transport', 'reverb')
            ->assertJsonPath('data.realtime.channel', "discussion.room.{$room->id}")
            ->assertJsonPath('data.realtime.connection_state', 'client_required')
            ->assertJsonMissingPath('data.realtime.connected');

        config(['discussions.realtime.enabled' => false]);
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertOk()
            ->assertJsonPath('data.realtime.configured', false)
            ->assertJsonPath('data.realtime.channel', null)
            ->assertJsonPath('data.realtime.connection_state', 'disabled');
    }

    public function test_reverb_rejects_client_events_and_wildcard_origins_are_not_configured(): void
    {
        $this->assertSame('none', config('reverb.apps.apps.0.accept_client_events_from'));
        $this->assertNotContains('*', config('reverb.apps.apps.0.allowed_origins'));
        $this->assertFalse(config('reverb.servers.reverb.scaling.enabled'));

        config(['reverb.apps.apps.0.allowed_origins' => ['*']]);
        $this->assertFalse(app(DiscussionRealtime::class)->configured());
        config(['reverb.apps.apps.0.allowed_origins' => []]);
        $this->assertFalse(app(DiscussionRealtime::class)->configured());
        config(['reverb.apps.apps.0.allowed_origins' => ['localhost:5173']]);
        $this->assertFalse(app(DiscussionRealtime::class)->configured());
        config(['reverb.apps.apps.0.allowed_origins' => ['http://localhost:5173/path']]);
        $this->assertFalse(app(DiscussionRealtime::class)->configured());
        config(['reverb.apps.apps.0.allowed_origins' => ['localhost', '127.0.0.1', 'vybe.example']]);
        $this->assertTrue(app(DiscussionRealtime::class)->configured());
    }

    public function test_delivery_job_checks_the_durable_fence_while_holding_database_delivery_locks(): void
    {
        [$member, $room] = $this->member();
        $event = new DiscussionMessageCreated($room->id, ['id' => 123, 'body' => 'Safe payload']);
        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldReceive('trigger')
            ->once()
            ->with(["presence-discussion.room.{$room->id}"], 'discussion.message.created', $event->broadcastWith(), [])
            ->andReturn((object) []);
        Broadcast::connection('reverb')->setPusher($pusher);

        (new DeliverDiscussionBroadcast($event))->handle(app(DiscussionRealtimeDeliveryGate::class));

        $this->assertDatabaseCount('discussion_realtime_revocations', 0);
        $this->assertDatabaseHas('discussion_realtime_delivery_locks', ['id' => 1, 'name' => 'global']);
        $this->assertSame($member->id, $room->created_by);
    }

    public function test_room_ban_creates_a_durable_fence_but_mute_does_not_revoke_read_access(): void
    {
        Queue::fake();
        [$member, $room, $membership] = $this->member();
        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);

        app(DiscussionModerationService::class)->member(
            $moderator,
            $room->id,
            $member->id,
            DiscussionRoomMember::STATUS_MUTED,
            'Development test',
        );
        $this->assertDatabaseCount('discussion_realtime_revocations', 0);

        app(DiscussionModerationService::class)->member(
            $moderator,
            $room->id,
            $member->id,
            DiscussionRoomMember::STATUS_BANNED,
            'Development test',
        );

        $revocation = DiscussionRealtimeRevocation::query()->sole();
        $this->assertSame($member->id, $revocation->user_id);
        $this->assertSame($room->id, $revocation->discussion_room_id);
        Queue::assertPushedOn('broadcasts', TerminateDiscussionRealtimeConnections::class);
        $this->assertDatabaseHas('administrative_actions', [
            'action' => 'discussion.member_banned',
            'target_id' => $membership->id,
        ]);

        $event = new DiscussionMessageCreated($room->id, ['id' => 123]);
        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldNotReceive('trigger');
        Broadcast::connection('reverb')->setPusher($pusher);
        (new DeliverDiscussionBroadcast($event))->handle(app(DiscussionRealtimeDeliveryGate::class));

        $this->signIn($member);
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => "presence-discussion.room.{$room->id}",
        ])->assertForbidden();
    }

    public function test_supported_reverb_termination_clears_fence_and_allows_later_broadcasts(): void
    {
        Queue::fake();
        [$member, $room, $membership] = $this->member();
        $membership->update(['status' => DiscussionRoomMember::STATUS_BANNED]);
        $revocation = DiscussionRealtimeRevocation::query()->sole();

        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldReceive('terminateUserConnections')
            ->once()
            ->with((string) $member->id)
            ->andReturn((object) []);
        Broadcast::connection('reverb')->setPusher($pusher);

        (new TerminateDiscussionRealtimeConnections($revocation->id))->handle();

        $this->assertDatabaseCount('discussion_realtime_revocations', 0);
        $event = new DiscussionMessageCreated($room->id, ['id' => 123]);
        $this->assertCount(1, $event->broadcastOn());
    }

    public function test_failed_connection_termination_keeps_fence_and_never_rolls_back_moderation(): void
    {
        Queue::fake();
        [$member, $room, $membership] = $this->member();
        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        app(DiscussionModerationService::class)->member(
            $moderator,
            $room->id,
            $member->id,
            DiscussionRoomMember::STATUS_BANNED,
            'Development test',
        );
        $revocation = DiscussionRealtimeRevocation::query()->sole();

        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldReceive('terminateUserConnections')
            ->once()
            ->andThrow(new \RuntimeException('Simulated Reverb outage'));
        Broadcast::connection('reverb')->setPusher($pusher);

        try {
            (new TerminateDiscussionRealtimeConnections($revocation->id))->handle();
            $this->fail('The simulated Reverb failure should be rethrown for bounded queue retry.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Simulated Reverb outage', $exception->getMessage());
        }

        $this->assertDatabaseHas('discussion_room_members', [
            'id' => $membership->id,
            'status' => DiscussionRoomMember::STATUS_BANNED,
        ]);
        $this->assertDatabaseHas('discussion_realtime_revocations', [
            'id' => $revocation->id,
            'attempts' => 1,
            'last_error_code' => 'RuntimeException',
        ]);
        $this->assertDatabaseHas('administrative_actions', [
            'action' => 'discussion.member_banned',
            'target_id' => $membership->id,
        ]);
        $event = new DiscussionMessageCreated($room->id, ['id' => 123]);
        $pusher->shouldNotReceive('trigger');
        (new DeliverDiscussionBroadcast($event))->handle(app(DiscussionRealtimeDeliveryGate::class));
    }

    public function test_global_access_loss_fences_all_rooms_and_reconnect_is_rejected(): void
    {
        Queue::fake();
        [$member, $room] = $this->member();
        $otherRoom = DiscussionRoom::query()->create(['tmdb_id' => 603, 'created_by' => $member->id]);

        $member->forceFill(['account_status' => User::STATUS_DEACTIVATED])->save();

        $revocation = DiscussionRealtimeRevocation::query()->sole();
        $this->assertNull($revocation->discussion_room_id);
        $pusher = Mockery::mock(Pusher::class);
        $pusher->shouldNotReceive('trigger');
        Broadcast::connection('reverb')->setPusher($pusher);
        (new DeliverDiscussionBroadcast(new DiscussionMessageCreated($room->id, ['id' => 1])))
            ->handle(app(DiscussionRealtimeDeliveryGate::class));
        (new DeliverDiscussionBroadcast(new DiscussionMessageCreated($otherRoom->id, ['id' => 2])))
            ->handle(app(DiscussionRealtimeDeliveryGate::class));
        Queue::assertPushedOn('broadcasts', TerminateDiscussionRealtimeConnections::class);

        $this->signIn($member);
        $this->postJson('/broadcasting/auth', [
            'socket_id' => '123.456',
            'channel_name' => "presence-discussion.room.{$room->id}",
        ])->assertForbidden();
    }

    public function test_logout_queues_global_connection_termination_without_exposing_user_data(): void
    {
        Queue::fake();
        [$member] = $this->member();
        $this->signIn($member);

        $this->postJson('/api/v1/auth/logout')->assertNoContent();

        $revocation = DiscussionRealtimeRevocation::query()->sole();
        $this->assertSame($member->id, $revocation->user_id);
        $this->assertNull($revocation->discussion_room_id);
        Queue::assertPushedOn('broadcasts', TerminateDiscussionRealtimeConnections::class);
    }
}

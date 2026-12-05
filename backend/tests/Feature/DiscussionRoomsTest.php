<?php

namespace Tests\Feature;

use App\Models\AdministrativeAction;
use App\Models\DiscussionMessage;
use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Tests\TestCase;

class DiscussionRoomsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'server-only-test-token']);
        Http::preventStrayRequests();
    }

    private function signIn(User $user): void
    {
        Auth::forgetGuards();
        $this->actingAs($user, 'web');
    }

    private function fakeMovie(int $tmdbId = 27205): void
    {
        Http::fake(['*' => Http::response(['data' => [
            'tmdb_id' => $tmdbId, 'title' => 'Inception', 'original_title' => null, 'overview' => null,
            'poster_path' => null, 'backdrop_path' => null, 'release_date' => '2010-07-16',
            'runtime' => 148, 'original_language' => 'en', 'genres' => [],
            'tmdb_rating' => 8.4, 'tmdb_vote_count' => 100,
        ], 'meta' => ['stale' => false]])]);
    }

    /** @return array{0: DiscussionRoom, 1: DiscussionRoomMember} */
    private function room(User $user, int $tmdbId = 27205): array
    {
        $this->fakeMovie($tmdbId);
        $this->signIn($user);
        $response = $this->postJson("/api/v1/movies/{$tmdbId}/discussion-room/join")->assertSuccessful();

        return [
            DiscussionRoom::query()->findOrFail((int) $response->json('data.id')),
            DiscussionRoomMember::query()->where('discussion_room_id', $response->json('data.id'))->where('user_id', $user->id)->firstOrFail(),
        ];
    }

    private function message(DiscussionRoom $room, User $user, string $body, ?string $nonce = null): DiscussionMessage
    {
        return DiscussionMessage::query()->create([
            'discussion_room_id' => $room->id, 'user_id' => $user->id, 'body' => $body,
            'client_nonce' => $nonce ?? (string) Str::uuid(), 'visibility' => DiscussionMessage::VISIBILITY_VISIBLE,
        ])->load('author:id,username,avatar_url');
    }

    public function test_schema_is_additive_and_constraints_prevent_duplicate_rooms_memberships_and_nonces(): void
    {
        $this->assertTrue(Schema::hasColumns('discussion_rooms', ['tmdb_id', 'status', 'closed_at', 'closed_by']));
        $this->assertTrue(Schema::hasColumns('discussion_room_members', ['status', 'joined_at', 'left_at', 'moderated_by']));
        $this->assertTrue(Schema::hasColumns('discussion_messages', ['body', 'client_nonce', 'visibility', 'hidden_at']));

        $user = User::factory()->create();
        $room = DiscussionRoom::query()->create(['tmdb_id' => 27205, 'created_by' => $user->id]);
        DiscussionRoomMember::query()->create(['discussion_room_id' => $room->id, 'user_id' => $user->id, 'joined_at' => now()]);
        $nonce = (string) Str::uuid();
        $this->message($room, $user, 'First', $nonce);

        foreach ([
            fn () => DiscussionRoom::query()->create(['tmdb_id' => 27205, 'created_by' => $user->id]),
            fn () => DiscussionRoomMember::query()->create(['discussion_room_id' => $room->id, 'user_id' => $user->id, 'joined_at' => now()]),
            fn () => $this->message($room, $user, 'Duplicate', $nonce),
        ] as $duplicate) {
            try {
                $duplicate();
                $this->fail('Expected a database uniqueness violation.');
            } catch (QueryException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_join_requires_an_active_verified_account_and_strict_movie_identifier(): void
    {
        Http::fake();
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertUnauthorized();
        $this->signIn(User::factory()->unverified()->create());
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertForbidden();
        $restricted = User::factory()->create(['account_status' => User::STATUS_RESTRICTED]);
        $this->signIn($restricted);
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->signIn(User::factory()->create(['account_status' => User::STATUS_BANNED]));
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_BANNED');
        $this->signIn(User::factory()->create());
        $this->postJson('/api/v1/movies/0/discussion-room/join')->assertUnprocessable();
        $this->postJson('/api/v1/movies/not-a-movie/discussion-room/join')->assertUnprocessable();
        $this->postJson('/api/v1/movies/27205/discussion-room/join?extra=1')->assertUnprocessable();
        $this->postJson('/api/v1/movies/27205/discussion-room/join', ['user_id' => 1])->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_reconnect_lookup_rechecks_visibility_and_room_access(): void
    {
        $user = User::factory()->create();
        [$room] = $this->room($user);
        $changed = $this->message($room, $user, 'Visibility changed while offline');
        $visible = $this->message($room, $user, 'Still visible');
        $other = DiscussionRoom::query()->create(['tmdb_id' => 550, 'created_by' => $user->id]);
        $outside = $this->message($other, $user, 'Different room');
        $history = "/api/v1/discussion-rooms/{$room->id}/messages";
        $ids = "?ids[]={$changed->id}&ids[]={$visible->id}&ids[]={$outside->id}";

        $changed->update(['visibility' => 'hidden', 'hidden_at' => now()]);
        $this->getJson($history.$ids)->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $visible->id);
        $changed->update(['visibility' => 'visible', 'hidden_at' => null]);
        $this->getJson($history.$ids)->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.id', $changed->id);
        $this->getJson($history.$ids.'&after_id=1')->assertUnprocessable();
        $this->getJson($history.'?'.http_build_query(['ids' => range(1, 51)]))->assertUnprocessable();
        $this->signIn(User::factory()->create());
        $this->getJson($history.$ids)->assertNotFound();
    }

    public function test_restricted_member_can_resolve_an_existing_room_without_joining_or_rejoining(): void
    {
        $member = User::factory()->create();
        [$room, $membership] = $this->room($member);
        $member->forceFill(['account_status' => User::STATUS_RESTRICTED])->save();
        $this->signIn($member->fresh());

        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertOk()
            ->assertJsonPath('data.id', $room->id)
            ->assertJsonPath('data.membership.status', 'active')
            ->assertJsonPath('data.membership.can_send', false);

        $membership->update(['left_at' => now()]);
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertStatus(403)
            ->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->assertDatabaseCount('discussion_room_members', 1);
    }

    public function test_first_join_validates_catalog_once_and_reuses_one_canonical_room(): void
    {
        $this->fakeMovie();
        $first = User::factory()->create();
        $second = User::factory()->create();
        $this->signIn($first);
        $created = $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertCreated()
            ->assertJsonPath('data.tmdb_id', 27205)->assertJsonPath('data.membership.status', 'active')
            ->assertJsonPath('data.membership.can_send', true)->assertJsonPath('data.realtime.configured', false)
            ->assertJsonPath('data.realtime.connection_state', 'disabled')
            ->assertJsonMissingPath('data.created_by');
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertOk()
            ->assertJsonPath('data.id', $created->json('data.id'));
        $this->signIn($second);
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertOk()
            ->assertJsonPath('data.id', $created->json('data.id'));

        $this->assertDatabaseCount('discussion_rooms', 1);
        $this->assertDatabaseCount('discussion_room_members', 2);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => $request->url() === 'http://catalog.test/api/internal/v1/movies/27205'
            && $request->hasHeader('X-VYBE-Service-Token', 'server-only-test-token')
            && ! $request->hasHeader('Cookie'));
    }

    public function test_first_join_translates_catalog_not_found_and_failure_without_persisting_room(): void
    {
        $this->signIn(User::factory()->create());
        Http::fakeSequence()
            ->push(['message' => 'private upstream', 'code' => 'MOVIE_NOT_FOUND'], 404)
            ->push(['secret' => 'private upstream'], 503);
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertNotFound()
            ->assertExactJson(['message' => 'Movie not found', 'code' => 'MOVIE_NOT_FOUND']);
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertStatus(503)
            ->assertExactJson(['message' => 'Movie service unavailable', 'code' => 'UPSTREAM_UNAVAILABLE']);
        $this->assertDatabaseCount('discussion_rooms', 0);
    }

    public function test_room_access_is_member_scoped_and_restricted_members_retain_read_and_leave_only(): void
    {
        $member = User::factory()->create();
        [$room] = $this->room($member);
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertOk()
            ->assertJsonPath('data.membership.status', 'active')->assertJsonMissingPath('data.email');

        $this->signIn(User::factory()->create());
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertNotFound()
            ->assertJsonPath('code', 'DISCUSSION_ROOM_NOT_FOUND');
        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $this->signIn($moderator);
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertOk()->assertJsonPath('data.membership', null);

        $member->account_status = User::STATUS_RESTRICTED;
        $member->save();
        $this->signIn($member->fresh());
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertOk()->assertJsonPath('data.membership.can_send', false);
        $this->postJson("/api/v1/discussion-rooms/{$room->id}/messages", ['body' => 'No', 'client_nonce' => (string) Str::uuid()])
            ->assertStatus(403)->assertJsonPath('code', 'ACCOUNT_RESTRICTED');
        $this->deleteJson("/api/v1/discussion-rooms/{$room->id}/membership")->assertNoContent();
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertNotFound()
            ->assertJsonPath('code', 'DISCUSSION_ROOM_NOT_FOUND');
    }

    public function test_message_validation_normalization_and_nonce_replay_are_safe(): void
    {
        $user = User::factory()->create();
        [$room] = $this->room($user);
        $nonce = (string) Str::uuid();
        $url = "/api/v1/discussion-rooms/{$room->id}/messages";
        $this->postJson($url, ['body' => "  Hello\r\nworld  ", 'client_nonce' => $nonce])->assertCreated()
            ->assertJsonPath('data.body', "Hello\nworld")->assertJsonPath('data.client_nonce', $nonce)
            ->assertJsonPath('data.author.username', $user->username)->assertJsonPath('meta.idempotent_replay', false)
            ->assertJsonMissingPath('data.author.email')->assertJsonMissingPath('data.moderation_reason');
        $this->postJson($url, ['body' => "Hello\nworld", 'client_nonce' => $nonce])->assertOk()
            ->assertJsonPath('meta.idempotent_replay', true);
        $this->postJson($url, ['body' => 'Different', 'client_nonce' => $nonce])->assertStatus(409)
            ->assertJsonPath('code', 'MESSAGE_NONCE_CONFLICT');
        $this->postJson($url, ['body' => "unsafe\tcontrol", 'client_nonce' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($url, ['body' => str_repeat('é', 1001), 'client_nonce' => (string) Str::uuid()])->assertUnprocessable();
        $this->postJson($url, ['body' => 'Valid', 'client_nonce' => 'not-a-uuid'])->assertUnprocessable();
        $this->postJson($url, ['body' => 'Valid', 'client_nonce' => (string) Str::uuid(), 'user_id' => $user->id])->assertUnprocessable();
        $this->assertDatabaseCount('discussion_messages', 1);
        $this->assertDatabaseHas('discussion_messages', ['body' => "Hello\nworld"]);
    }

    public function test_history_is_bounded_stably_ordered_and_hides_moderated_content_from_members(): void
    {
        $user = User::factory()->create();
        [$room] = $this->room($user);
        $messages = collect(range(1, 6))->map(fn ($number) => $this->message($room, $user, "Message {$number}"));
        $hidden = $messages[4];
        $hidden->update(['visibility' => DiscussionMessage::VISIBILITY_HIDDEN, 'hidden_at' => now()]);

        $initial = $this->getJson("/api/v1/discussion-rooms/{$room->id}/messages?limit=2")->assertOk()
            ->assertJsonCount(2, 'data')->assertJsonPath('meta.has_more', true);
        $this->assertSame([$messages[3]->id, $messages[5]->id], array_column($initial->json('data'), 'id'));
        $this->assertStringNotContainsString('Message 5', $initial->getContent());

        $before = $this->getJson("/api/v1/discussion-rooms/{$room->id}/messages?before_id={$messages[3]->id}&limit=2")
            ->assertOk()->json('data');
        $this->assertSame([$messages[1]->id, $messages[2]->id], array_column($before, 'id'));
        $after = $this->getJson("/api/v1/discussion-rooms/{$room->id}/messages?after_id={$messages[2]->id}&limit=2")
            ->assertOk()->json('data');
        $this->assertSame([$messages[3]->id, $messages[5]->id], array_column($after, 'id'));
        $this->getJson("/api/v1/discussion-rooms/{$room->id}/messages?before_id=1&after_id=2")->assertUnprocessable();
        $this->getJson("/api/v1/discussion-rooms/{$room->id}/messages?limit=51")->assertUnprocessable();

        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $this->signIn($moderator);
        $moderatorHistory = $this->getJson("/api/v1/discussion-rooms/{$room->id}/messages?after_id={$messages[3]->id}")->assertOk();
        $moderatorHistory->assertJsonFragment(['id' => $hidden->id, 'visibility' => 'hidden'])
            ->assertJsonMissing(['body' => 'Message 5'])->assertJsonMissingPath('data.0.moderation_reason');
    }

    public function test_moderation_enforces_roles_and_audits_state_changes_without_message_content(): void
    {
        $member = User::factory()->create();
        [$room, $membership] = $this->room($member);
        $message = $this->message($room, $member, 'Private discussion text');
        $ordinary = User::factory()->create();
        $this->signIn($ordinary);
        $this->putJson("/api/v1/admin/discussion/messages/{$message->id}/visibility", [
            'visibility' => 'hidden', 'reason' => 'Harassment',
        ])->assertForbidden();

        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $this->signIn($moderator);
        $this->putJson("/api/v1/admin/discussion/messages/{$message->id}/visibility", [
            'visibility' => 'hidden', 'reason' => 'Harassment',
        ])->assertOk()->assertJsonPath('data.visibility', 'hidden')->assertJsonMissingPath('data.body');
        $this->putJson("/api/v1/admin/discussion/messages/{$message->id}/visibility", [
            'visibility' => 'hidden', 'reason' => 'Different',
        ])->assertOk();
        $this->putJson("/api/v1/admin/discussion/rooms/{$room->id}/members/{$member->id}/status", [
            'status' => 'muted', 'reason' => 'Repeated abuse',
        ])->assertOk()->assertJsonPath('data.status', 'muted')->assertJsonMissingPath('data.moderation_reason');
        $this->putJson("/api/v1/admin/discussion/rooms/{$room->id}/status", [
            'status' => 'closed', 'reason' => 'Cooling off',
        ])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->assertDatabaseCount('administrative_actions', 3);
        $this->assertDatabaseHas('administrative_actions', [
            'actor_id' => $moderator->id, 'action' => 'discussion.message_hidden',
            'target_type' => 'discussion_message', 'target_id' => $message->id,
        ]);
        $audit = AdministrativeAction::query()->where('action', 'discussion.message_hidden')->firstOrFail();
        $this->assertStringNotContainsString('Private discussion text', json_encode($audit->details));

        $this->signIn($member);
        $this->postJson("/api/v1/discussion-rooms/{$room->id}/messages", [
            'body' => 'Blocked', 'client_nonce' => (string) Str::uuid(),
        ])->assertStatus(403)->assertJsonPath('code', 'ROOM_MEMBERSHIP_MUTED');
        $membership->refresh();
        $this->assertSame('Repeated abuse', $membership->moderation_reason);
    }

    public function test_ban_and_room_closure_are_enforced_and_restricted_moderators_cannot_write(): void
    {
        $member = User::factory()->create();
        [$room] = $this->room($member);
        $moderator = User::factory()->create(['role' => User::ROLE_MODERATOR]);
        $this->signIn($moderator);
        $this->putJson("/api/v1/admin/discussion/rooms/{$room->id}/members/{$member->id}/status", [
            'status' => 'banned', 'reason' => 'Abuse',
        ])->assertOk();
        $this->signIn($member);
        $this->getJson("/api/v1/discussion-rooms/{$room->id}")->assertStatus(403)->assertJsonPath('code', 'ROOM_MEMBERSHIP_BANNED');

        $this->signIn($moderator);
        $this->putJson("/api/v1/admin/discussion/rooms/{$room->id}/members/{$member->id}/status", [
            'status' => 'active', 'reason' => 'Appeal accepted',
        ])->assertOk();
        $this->putJson("/api/v1/admin/discussion/rooms/{$room->id}/status", [
            'status' => 'closed', 'reason' => 'Archived',
        ])->assertOk();
        $this->signIn($member);
        $this->postJson("/api/v1/discussion-rooms/{$room->id}/messages", [
            'body' => 'Blocked by closure', 'client_nonce' => (string) Str::uuid(),
        ])->assertStatus(409)->assertJsonPath('code', 'ROOM_CLOSED');
        $newUser = User::factory()->create();
        $this->signIn($newUser);
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertStatus(409)->assertJsonPath('code', 'ROOM_CLOSED');

        $restrictedModerator = User::factory()->create([
            'role' => User::ROLE_MODERATOR, 'account_status' => User::STATUS_RESTRICTED,
        ]);
        $this->signIn($restrictedModerator);
        $this->putJson("/api/v1/admin/discussion/rooms/{$room->id}/status", ['status' => 'open'])
            ->assertStatus(403)->assertJsonPath('code', 'FORBIDDEN');
    }

    public function test_moderation_and_audit_are_atomic(): void
    {
        $member = User::factory()->create();
        [$room] = $this->room($member);
        $message = $this->message($room, $member, 'Retained when audit fails');
        $this->signIn(User::factory()->create(['role' => User::ROLE_MODERATOR]));
        AdministrativeAction::creating(fn () => throw new \RuntimeException('Audit failure'));
        try {
            $this->putJson("/api/v1/admin/discussion/messages/{$message->id}/visibility", [
                'visibility' => 'hidden', 'reason' => 'Unsafe',
            ])->assertStatus(500);
        } finally {
            AdministrativeAction::flushEventListeners();
        }
        $this->assertSame(DiscussionMessage::VISIBILITY_VISIBLE, $message->fresh()->visibility);
        $this->assertDatabaseCount('administrative_actions', 0);
    }

    public function test_discussion_writes_keep_existing_csrf_boundary(): void
    {
        $user = User::factory()->create();
        $this->fakeMovie();
        $this->signIn($user);
        $this->app->instance('env', 'local');
        $this->postJson('/api/v1/movies/27205/discussion-room/join')->assertStatus(419);
        $csrf = $this->getJson('/sanctum/csrf-cookie');
        $this->withHeader('X-XSRF-TOKEN', $csrf->getCookie('XSRF-TOKEN', false)->getValue())
            ->postJson('/api/v1/movies/27205/discussion-room/join')->assertCreated();
        $this->assertDatabaseCount('discussion_rooms', 1);
    }

    public function test_join_and_message_rate_limits_are_conservative_and_return_retry_after(): void
    {
        $user = User::factory()->create();
        $this->signIn($user);
        Http::fake(function ($request) {
            $id = (int) basename($request->url());

            return Http::response(['data' => [
                'tmdb_id' => $id, 'title' => 'Movie', 'original_title' => null, 'overview' => null,
                'poster_path' => null, 'backdrop_path' => null, 'release_date' => null, 'runtime' => null,
                'original_language' => 'en', 'genres' => [], 'tmdb_rating' => null, 'tmdb_vote_count' => null,
            ], 'meta' => ['stale' => false]]);
        });
        for ($id = 1; $id <= 20; $id++) {
            $this->postJson("/api/v1/movies/{$id}/discussion-room/join")->assertSuccessful();
        }
        $this->postJson('/api/v1/movies/21/discussion-room/join')->assertTooManyRequests()->assertHeader('Retry-After');

        $room = DiscussionRoom::query()->where('tmdb_id', 1)->firstOrFail();
        for ($number = 1; $number <= 10; $number++) {
            $this->postJson("/api/v1/discussion-rooms/{$room->id}/messages", [
                'body' => "Message {$number}", 'client_nonce' => (string) Str::uuid(),
            ])->assertCreated();
        }
        $this->postJson("/api/v1/discussion-rooms/{$room->id}/messages", [
            'body' => 'Message 11', 'client_nonce' => (string) Str::uuid(),
        ])->assertTooManyRequests()->assertHeader('Retry-After');
        $this->assertDatabaseCount('discussion_messages', 10);
    }
}

<?php

namespace Tests\Feature;

use App\Enums\MovieNightRsvp;
use App\Models\MovieNight;
use App\Models\MovieNightInvitation;
use App\Models\MovieNightMovie;
use App\Models\SocialNotification;
use App\Models\User;
use App\Services\MovieNights\MovieNightInvitationService;
use App\Services\MovieNights\MovieNightNotificationService;
use App\Services\MovieNights\MovieNightService;
use App\Services\MovieNights\MovieNightTransitions;
use App\Services\MovieNights\MovieNightVotingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class MovieNightNotificationsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    private function night(?User $host = null): MovieNight
    {
        return app(MovieNightService::class)->create($host ?? User::factory()->create(), ['title' => 'Private event',
            'starts_at' => now()->addDays(2)->format('Y-m-d\TH:i:s\Z'), 'timezone' => 'UTC',
            'location' => 'Never expose this address', 'meeting_url' => 'https://example.test/private-room']);
    }

    private function invite(MovieNight $night, User $user, MovieNightRsvp $status = MovieNightRsvp::Pending): MovieNightInvitation
    {
        $invitation = new MovieNightInvitation(['rsvp_status' => $status]);
        $invitation->movieNight()->associate($night);
        $invitation->invitedUser()->associate($user);
        $invitation->save();

        return $invitation;
    }

    private function perform(string $kind, MovieNight $night, User $host, User $member): void
    {
        match ($kind) {
            'movie_night_invitation' => app(MovieNightInvitationService::class)->create($host, $night->id, $member->id),
            'movie_night_invitation_accepted' => app(MovieNightTransitions::class)->respond($member, $night->id, MovieNightRsvp::Accepted),
            'movie_night_invitation_declined' => app(MovieNightTransitions::class)->respond($member, $night->id, MovieNightRsvp::Declined),
            'movie_night_rescheduled' => app(MovieNightService::class)->update($host, $night->id, ['starts_at' => now()->addDays(3)->format('Y-m-d\TH:i:s\Z')]),
            'movie_night_cancelled' => app(MovieNightService::class)->cancel($host, $night->id),
            'movie_night_winner_selected' => $this->finalize($night, $host),
        };
    }

    private function finalize(MovieNight $night, User $host): void
    {
        $movie = new MovieNightMovie(['tmdb_id' => 550]);
        $movie->movieNight()->associate($night);
        $movie->nominatedBy()->associate($host);
        $movie->save();
        app(MovieNightVotingService::class)->cast($host, $night->id, $movie->id);
        app(MovieNightTransitions::class)->finalize($host, $night->id);
    }

    public static function kinds(): array
    {
        return array_map(fn ($kind) => [$kind], MovieNightNotificationService::KINDS);
    }

    #[DataProvider('kinds')]
    public function test_each_event_has_an_owned_minimal_system_projection(string $kind): void
    {
        [$host, $member, $outsider] = User::factory()->count(3)->create()->all();
        $night = $this->night($host);
        if ($kind !== 'movie_night_invitation') {
            $this->invite($night, $member, $kind === 'movie_night_winner_selected' ? MovieNightRsvp::Accepted : MovieNightRsvp::Pending);
        }
        $this->perform($kind, $night, $host, $member);
        $recipient = in_array($kind, ['movie_night_invitation_accepted', 'movie_night_invitation_declined']) ? $host : $member;
        $row = SocialNotification::query()->sole();
        $this->assertSame($recipient->id, $row->recipient_id);
        $this->assertSame($kind, $row->kind);
        $this->assertNull($row->actor_id);
        $this->assertNull($row->report_id);
        $this->assertSame(1, $night->fresh()->notification_sequence);
        Auth::forgetGuards();
        $this->actingAs($recipient);
        $response = $this->get('/api/v1/me/notifications?category=system')->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $item = $response->json('data.0');
        $this->assertEqualsCanonicalizing(['id', 'kind', 'created_at', 'read_at', 'movie_night'], array_keys($item));
        $this->assertEqualsCanonicalizing(['id', 'title', 'starts_at', 'timezone', 'status', 'can_view_details'], array_keys($item['movie_night']));
        $this->assertStringNotContainsString('Never expose', $response->getContent());
        $this->assertStringNotContainsString('private-room', $response->getContent());
        $this->get('/api/v1/me/notifications?category=social')->assertJsonCount(0, 'data');
        $this->get('/api/v1/me/notifications/unread-count')->assertJsonPath('data.unread_count', 1);
        $this->patch('/api/v1/me/notifications/'.$row->id.'/read')->assertNoContent();
        $this->get('/api/v1/me/notifications/unread-count')->assertJsonPath('data.unread_count', 0);
        Auth::forgetGuards();
        $this->actingAs($outsider)->get('/api/v1/me/notifications')->assertJsonCount(0, 'data');
        $this->patch('/api/v1/me/notifications/'.$row->id.'/read')->assertNotFound();
    }

    public function test_real_rsvp_toggles_and_separate_events_never_collapse_into_lifetime_uniqueness(): void
    {
        [$host, $member] = User::factory()->count(2)->create()->all();
        foreach (range(1, 2) as $ignored) {
            $night = $this->night($host);
            $before = $night->updated_at;
            app(MovieNightInvitationService::class)->create($host, $night->id, $member->id);
            foreach ([MovieNightRsvp::Accepted, MovieNightRsvp::Accepted, MovieNightRsvp::Declined, MovieNightRsvp::Declined, MovieNightRsvp::Accepted] as $status) {
                app(MovieNightTransitions::class)->respond($member, $night->id, $status);
            }
            $this->assertSame(4, $night->fresh()->notification_sequence);
            $this->assertTrue($before->equalTo($night->fresh()->updated_at));
        }
        $this->assertDatabaseCount('social_notifications', 8);
        $this->assertSame(4, SocialNotification::query()->where('kind', 'movie_night_invitation_accepted')->count());
        $this->assertSame(2, SocialNotification::query()->where('kind', 'movie_night_invitation_declined')->count());
    }

    public static function fanout(): array
    {
        return [['movie_night_rescheduled'], ['movie_night_cancelled'], ['movie_night_winner_selected']];
    }

    #[DataProvider('fanout')]
    public function test_fanout_excludes_declined_ineligible_and_host_but_keeps_restricted_readers(string $kind): void
    {
        $host = User::factory()->create();
        $night = $this->night($host);
        $accepted = User::factory()->create();
        $restricted = User::factory()->create(['account_status' => 'restricted']);
        $pending = User::factory()->create();
        $declined = User::factory()->create();
        $banned = User::factory()->create(['account_status' => 'banned']);
        $this->invite($night, $accepted, MovieNightRsvp::Accepted);
        $this->invite($night, $restricted, MovieNightRsvp::Accepted);
        $this->invite($night, $pending);
        $this->invite($night, $declined, MovieNightRsvp::Declined);
        $this->invite($night, $banned, MovieNightRsvp::Accepted);
        $this->perform($kind, $night, $host, $accepted);
        $expected = [$accepted->id, $restricted->id];
        if ($kind !== 'movie_night_winner_selected') {
            $expected[] = $pending->id;
        }
        $this->assertEqualsCanonicalizing($expected, SocialNotification::query()->pluck('recipient_id')->all());
    }

    public function test_only_real_utc_reschedules_notify_and_history_uses_current_safe_metadata(): void
    {
        $host = User::factory()->create();
        $member = User::factory()->create();
        $night = $this->night($host);
        $this->invite($night, $member);
        $original = $night->starts_at->format('Y-m-d\TH:i:s\Z');
        $service = app(MovieNightService::class);
        $service->update($host, $night->id, ['starts_at' => $original, 'title' => 'Updated title', 'timezone' => 'Asia/Beirut']);
        $this->assertDatabaseCount('social_notifications', 0);
        $service->update($host, $night->id, ['starts_at' => now()->addDays(3)->format('Y-m-d\TH:i:s\Z')]);
        $service->update($host, $night->id, ['starts_at' => $original]);
        $this->assertDatabaseCount('social_notifications', 2);
        $this->actingAs($member)->get('/api/v1/me/notifications')->assertJsonPath('data.0.movie_night.title', 'Updated title')
            ->assertJsonPath('data.0.movie_night.can_view_details', false);
        $this->get('/api/v1/me/movie-nights/'.$night->id)->assertNotFound();
        $member->forceFill(['account_status' => 'banned'])->save();
        $this->get('/api/v1/me/notifications')->assertForbidden();
    }

    #[DataProvider('kinds')]
    public function test_insertion_failure_rolls_back_every_source_transition_and_sequence(string $kind): void
    {
        [$host, $member] = User::factory()->count(2)->create()->all();
        $night = $this->night($host);
        if ($kind !== 'movie_night_invitation') {
            $this->invite($night, $member, $kind === 'movie_night_winner_selected' ? MovieNightRsvp::Accepted : MovieNightRsvp::Pending);
        }
        $armed = true;
        DB::connection()->beforeExecuting(function (string $sql) use (&$armed): void {
            if ($armed && str_starts_with(strtolower($sql), 'insert into') && str_contains($sql, 'social_notifications')) {
                throw new \RuntimeException('Synthetic insertion failure.');
            }
        });
        try {
            $this->perform($kind, $night, $host, $member);
            $this->fail('Notification failure must abort the source transaction.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic insertion failure.', $e->getMessage());
        } finally {
            $armed = false;
        }
        $this->assertSame(0, $night->fresh()->notification_sequence);
        $this->assertSame('scheduled', $night->fresh()->status->value);
        $this->assertTrue($night->starts_at->equalTo($night->fresh()->starts_at));
        $this->assertDatabaseCount('social_notifications', 0);
        $invitation = $night->invitations()->first();
        if ($kind === 'movie_night_invitation') {
            $this->assertNull($invitation);
        } else {
            $this->assertSame($kind === 'movie_night_winner_selected' ? MovieNightRsvp::Accepted : MovieNightRsvp::Pending, $invitation->rsvp_status);
        }
    }

    public function test_missing_prelocked_recipient_aborts_without_late_user_locks(): void
    {
        $host = User::factory()->create();
        $night = $this->night($host);
        try {
            DB::transaction(function () use ($host, $night): void {
                $service = app(MovieNightNotificationService::class);
                $locked = $service->lockUsers($service->usersToLock($host, $night->id, 'movie_night_cancelled'));
                $this->invite($night, User::factory()->create());
                $event = MovieNight::query()->lockForUpdate()->findOrFail($night->id);
                $service->record($event, $host, 'movie_night_cancelled', $locked);
            });
            $this->fail('Changed recipient set must conflict.');
        } catch (HttpException $e) {
            $this->assertSame(409, $e->getStatusCode());
        }
        $this->assertSame(0, $night->fresh()->notification_sequence);
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public static function eligibility(): array
    {
        return [[['account_status' => 'active'], true], [['account_status' => 'restricted'], true],
            [['account_status' => 'banned'], false], [['account_status' => 'deactivated'], false],
            [['email_verified_at' => null], false], [['invitation_pending' => true], false]];
    }

    #[DataProvider('eligibility')]
    public function test_fanout_uses_fresh_recipient_notification_eligibility(array $attributes, bool $expected): void
    {
        $host = User::factory()->create();
        $member = User::factory()->create($attributes);
        $night = $this->night($host);
        $this->invite($night, $member);
        app(MovieNightService::class)->cancel($host, $night->id);
        $this->assertDatabaseCount('social_notifications', $expected ? 1 : 0);
    }

    public function test_winner_history_count_and_read_fail_closed_after_membership_revocation(): void
    {
        [$host, $member] = User::factory()->count(2)->create()->all();
        $night = $this->night($host);
        $invitation = $this->invite($night, $member, MovieNightRsvp::Accepted);
        $this->finalize($night, $host);
        $row = SocialNotification::query()->sole();
        $this->actingAs($member)->get('/api/v1/me/notifications')->assertJsonCount(1, 'data');
        // Simulate a future administrative/source change: read authorization must remain live.
        $invitation->forceFill(['rsvp_status' => MovieNightRsvp::Declined])->save();
        $this->get('/api/v1/me/notifications')->assertJsonCount(0, 'data');
        $this->get('/api/v1/me/notifications/unread-count')->assertJsonPath('data.unread_count', 0);
        $this->patch('/api/v1/me/notifications/'.$row->id.'/read')->assertNotFound();
        $this->assertDatabaseHas('social_notifications', ['id' => $row->id, 'read_at' => null]);
    }

    public function test_internal_writer_rejects_missing_invitation_source_on_every_engine(): void
    {
        $host = User::factory()->create();
        $night = $this->night($host);
        try {
            DB::transaction(function () use ($host, $night): void {
                $service = app(MovieNightNotificationService::class);
                $locked = $service->lockUsers([$host->id]);
                $event = MovieNight::query()->lockForUpdate()->findOrFail($night->id);
                $service->record($event, $host, 'movie_night_invitation', $locked);
            });
            $this->fail('Missing invitation source must fail even without a MySQL source CHECK.');
        } catch (\LogicException $e) {
            $this->assertStringContainsString('transitioned source', $e->getMessage());
        }
        $this->assertSame(0, $night->fresh()->notification_sequence);
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public function test_an_invitation_from_another_event_is_never_authorized_by_inbox_reads(): void
    {
        [$host, $member] = User::factory()->count(2)->create()->all();
        $night = $this->night($host);
        $other = $this->night($host);
        $invitation = $this->invite($other, $member);
        $night->forceFill(['notification_sequence' => 1])->save();
        $row = SocialNotification::create(['recipient_id' => $member->id, 'kind' => 'movie_night_invitation',
            'movie_night_id' => $night->id, 'movie_night_invitation_id' => $invitation->id, 'movie_night_event_sequence' => 1]);
        $this->actingAs($member)->get('/api/v1/me/notifications')->assertJsonCount(0, 'data');
        $this->get('/api/v1/me/notifications/unread-count')->assertJsonPath('data.unread_count', 0);
        $this->patch('/api/v1/me/notifications/'.$row->id.'/read')->assertNotFound();
    }
}

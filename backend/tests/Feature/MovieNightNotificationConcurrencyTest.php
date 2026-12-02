<?php

namespace Tests\Feature;

use App\Enums\MovieNightRsvp;
use App\Models\MovieNight;
use App\Models\MovieNightInvitation;
use App\Models\MovieNightMovie;
use App\Models\Report;
use App\Models\SocialNotification;
use App\Models\User;
use App\Services\FollowService;
use App\Services\MovieNights\MovieNightInvitationService;
use App\Services\MovieNights\MovieNightVotingService;
use App\Services\SocialNotificationService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\MigrationTestCase;

class MovieNightNotificationConcurrencyTest extends MigrationTestCase
{
    private array $workers = [];

    protected function setUp(): void
    {
        parent::setUp();
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Independent committed writers require disposable PostgreSQL/MySQL.');
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->workers as $worker) {
            if ($worker->isRunning()) {
                $worker->stop();
            }
        }
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function worker(string $action, User $actor, string|int $id, string|int $value = ''): Process
    {
        $flags = DB::getDriverName() === 'pgsql' ? ['-d', 'extension=pdo_pgsql'] : [];
        $worker = new Process([PHP_BINARY, ...$flags, base_path('tests/Support/movie-night-notification-writer.php'),
            $action, (string) $actor->id, (string) $id, (string) $value], base_path(), timeout: 30);
        $this->workers[] = $worker;
        $worker->start();
        $this->assertTrue($worker->waitUntil(fn ($type, $out) => str_contains($out, 'ready')));

        return $worker;
    }

    private function workerResult(Process $worker): array
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $this->assertSame(1, preg_match('/done:(\{[^\r\n]+\})/', $worker->getOutput(), $matches));

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function night(User $host, ?User $member = null, MovieNightRsvp $status = MovieNightRsvp::Pending): MovieNight
    {
        $night = new MovieNight(['title' => 'Concurrent notification', 'starts_at' => now()->addDays(2), 'timezone' => 'UTC']);
        $night->host()->associate($host);
        $night->save();
        if ($member) {
            $invitation = new MovieNightInvitation(['rsvp_status' => $status]);
            $invitation->movieNight()->associate($night);
            $invitation->invitedUser()->associate($member);
            $invitation->save();
        }

        return $night->refresh();
    }

    private function vote(MovieNight $night, User $host): void
    {
        $movie = new MovieNightMovie(['tmdb_id' => 550]);
        $movie->movieNight()->associate($night);
        $movie->nominatedBy()->associate($host);
        $movie->save();
        app(MovieNightVotingService::class)->cast($host, $night->id, $movie->id);
    }

    public static function races(): array
    {
        return [['invite', 'invite'], ['accept', 'accept'], ['cancel', 'finalize'], ['reschedule', 'cancel'], ['reschedule', 'finalize'], ['accept', 'finalize']];
    }

    #[DataProvider('races')]
    public function test_competing_domain_mutations_emit_only_committed_transitions(string $first, string $second): void
    {
        [$host, $member] = User::factory()->count(2)->create()->all();
        $night = $this->night($host, $first === 'invite' ? null : $member,
            $first === 'accept' ? MovieNightRsvp::Pending : MovieNightRsvp::Accepted);
        if ($second === 'finalize') {
            $this->vote($night, $host);
        }
        DB::beginTransaction();
        User::query()->whereKey(min($host->id, $member->id))->lockForUpdate()->first();
        $value = $first === 'invite' ? $member->id : now()->addDays(3)->format('Y-m-d\TH:i:s\Z');
        $a = $this->worker($first, $first === 'accept' ? $member : $host, $night->id, $value);
        $b = $this->worker($second, $second === 'accept' ? $member : $host, $night->id, $value);
        usleep(150000);
        $this->assertTrue($a->isRunning());
        $this->assertTrue($b->isRunning());
        DB::commit();
        $statuses = [$this->workerResult($a)['status'], $this->workerResult($b)['status']];
        foreach ($statuses as $status) {
            $this->assertContains($status, [200, 409]);
        }
        $this->assertContains(200, $statuses);
        $rows = SocialNotification::query()->get();
        if ($first === $second) {
            $this->assertCount(1, $rows);
        } elseif ($first === 'cancel') {
            $this->assertCount(1, $rows);
        } elseif ($first === 'accept') {
            $accepted = $night->invitations()->sole()->rsvp_status === MovieNightRsvp::Accepted;
            if ($statuses[1] === 409) {
                $this->assertSame(200, $statuses[0]);
                $this->assertSame('scheduled', $night->fresh()->status->value);
                $this->assertCount(1, $rows);
                $this->assertSame('movie_night_invitation_accepted', $rows->sole()->kind);
            } else {
                $this->assertSame('finalized', $night->fresh()->status->value);
                $this->assertCount($accepted ? 2 : 0, $rows);
            }
        } else {
            $this->assertCount(count(array_filter($statuses, fn ($s) => $s === 200)), $rows);
        }
        $this->assertSame($rows->count(), $rows->unique(fn ($n) => $n->movie_night_id.':'.$n->movie_night_event_sequence.':'.$n->recipient_id.':'.$n->kind)->count());
    }

    public function test_opposing_host_and_invitee_roles_use_the_same_sorted_prelocks(): void
    {
        [$a, $b] = User::factory()->count(2)->create()->all();
        $first = $this->night($a, $b);
        $second = $this->night($b, $a);
        DB::beginTransaction();
        User::query()->whereKey(min($a->id, $b->id))->lockForUpdate()->first();
        $one = $this->worker('accept', $b, $first->id);
        $two = $this->worker('accept', $a, $second->id);
        DB::commit();
        $this->assertSame(200, $this->workerResult($one)['status']);
        $this->assertSame(200, $this->workerResult($two)['status']);
        $this->assertEqualsCanonicalizing([$a->id, $b->id], SocialNotification::query()->pluck('recipient_id')->all());
    }

    public function test_bulk_first_blocks_invitation_producer_and_leaves_new_delivery_unread(): void
    {
        [$host, $member, $actor] = User::factory()->count(3)->create()->all();
        $night = $this->night($host);
        app(FollowService::class)->change($actor, $member->id, true);
        $boundary = app(SocialNotificationService::class)->unread($member)['read_through_id'];
        DB::beginTransaction();
        app(SocialNotificationService::class)->read($member, $boundary, true);
        $producer = $this->worker('invite', $host, $night->id, $member->id);
        usleep(150000);
        $this->assertTrue($producer->isRunning());
        $this->assertDatabaseCount('social_notifications', 1);
        DB::commit();
        $this->assertSame(200, $this->workerResult($producer)['status']);
        $this->assertDatabaseHas('social_notifications', ['recipient_id' => $member->id, 'kind' => 'movie_night_invitation', 'read_at' => null]);
        $this->assertSame(1, app(SocialNotificationService::class)->unread($member)['unread_count']);
    }

    public function test_lower_uncommitted_movie_delivery_survives_observed_bulk_boundary(): void
    {
        [$host, $member, $actor, $other, $otherActor] = User::factory()->count(5)->create()->all();
        $night = $this->night($host);
        app(FollowService::class)->change($actor, $member->id, true);
        $boundary = app(SocialNotificationService::class)->unread($member)['read_through_id'];
        DB::beginTransaction();
        app(MovieNightInvitationService::class)->create($host, $night->id, $member->id);
        $higher = $this->worker('follow', $otherActor, $other->id);
        $this->assertSame(200, $this->workerResult($higher)['status']);
        $observer = $this->workerResult($this->worker('count', $member, 0));
        $this->assertSame($boundary, $observer['data']['read_through_id']);
        $bulk = $this->worker('bulk', $member, $boundary);
        usleep(150000);
        $this->assertTrue($bulk->isRunning());
        DB::commit();
        $this->assertSame(200, $this->workerResult($bulk)['status']);
        $this->assertDatabaseHas('social_notifications', ['recipient_id' => $member->id, 'kind' => 'movie_night_invitation', 'read_at' => null]);
    }

    public function test_movie_follow_and_report_producers_share_recipient_serialization(): void
    {
        [$host, $member, $follower] = User::factory()->count(3)->create()->all();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $night = $this->night($host);
        $report = Report::create(['reporter_id' => $member->id, 'target_type' => 'review', 'target_id' => 999, 'reason' => 'spam', 'status' => 'pending']);
        DB::beginTransaction();
        User::query()->whereKey($member->id)->lockForUpdate()->first();
        $workers = [$this->worker('invite', $host, $night->id, $member->id),
            $this->worker('follow', $follower, $member->id), $this->worker('dismiss', $moderator, $report->id)];
        DB::commit();
        foreach ($workers as $worker) {
            $this->assertSame(200, $this->workerResult($worker)['status']);
        }
        $this->assertEqualsCanonicalizing(['follow', 'report_reviewed', 'movie_night_invitation'], SocialNotification::query()->pluck('kind')->all());
        $this->assertSame(3, app(SocialNotificationService::class)->unread($member)['unread_count']);
    }
}

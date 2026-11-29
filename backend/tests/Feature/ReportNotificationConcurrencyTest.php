<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\SocialNotification;
use App\Models\User;
use App\Services\ModerationService;
use App\Services\SocialNotificationService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\MigrationTestCase;

class ReportNotificationConcurrencyTest extends MigrationTestCase
{
    private array $workers = [];

    private function network(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Independent committed writers require disposable PostgreSQL/MySQL.');
        }
    }

    private function report(User $recipient): Report
    {
        $review = User::factory()->create()->reviews()->create(['tmdb_id' => 550, 'body' => 'Concurrent fixture.', 'contains_spoilers' => false]);

        return Report::create(['reporter_id' => $recipient->id, 'target_type' => 'review', 'target_id' => $review->id, 'reason' => 'spam', 'status' => 'pending']);
    }

    private function worker(string $action, User $actor, string|int $source): Process
    {
        $flags = DB::getDriverName() === 'pgsql' ? ['-d', 'extension=pdo_pgsql'] : [];
        $worker = new Process([PHP_BINARY, ...$flags, base_path('tests/Support/report-notification-writer.php'), $action, (string) $actor->id, (string) $source], base_path(), timeout: 30);
        $this->workers[] = $worker;
        $worker->start();
        $this->assertTrue($worker->waitUntil(fn ($type, $output) => str_contains($output, 'ready')));

        return $worker;
    }

    private function committed(Process $worker): void
    {
        $this->assertSame(0, $worker->wait(), $worker->getErrorOutput());
        $this->assertStringContainsString('committed', $worker->getOutput());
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

    public static function competing(): array
    {
        return [['duplicate'], ['resolve_dismiss'], ['distinct'], ['opposing']];
    }

    #[DataProvider('competing')]
    public function test_competing_moderators_serialize_before_domain_locks(string $case): void
    {
        $this->network();
        [$a, $b] = User::factory()->count(2)->create(['role' => 'moderator'])->all();
        $recipient = $case === 'opposing' ? $b : User::factory()->create();
        $firstReport = $this->report($recipient);
        $secondReport = $case === 'opposing' ? $this->report($a) : ($case === 'distinct' ? $this->report($recipient) : $firstReport);
        DB::beginTransaction();
        User::whereKey($case === 'opposing' ? min($a->id, $b->id) : $recipient->id)->lockForUpdate()->first();
        $first = $this->worker('dismiss', $a, $firstReport->id);
        $second = $this->worker($case === 'resolve_dismiss' ? 'resolve' : 'dismiss', $b, $secondReport->id);
        usleep(100000);
        $this->assertTrue($first->isRunning());
        $this->assertTrue($second->isRunning());
        DB::commit();
        $this->assertSame(0, $first->wait(), $first->getErrorOutput());
        $this->assertSame(0, $second->wait(), $second->getErrorOutput());
        $expected = in_array($case, ['distinct', 'opposing'], true) ? 2 : 1;
        $this->assertDatabaseCount('social_notifications', $expected);
        $this->assertDatabaseCount('administrative_actions', $expected);
        if ($case === 'resolve_dismiss') {
            $this->assertSame(1, substr_count($first->getOutput().$second->getOutput(), 'conflict'));
        }
    }

    public static function orderings(): array
    {
        return [[true], [false]];
    }

    #[DataProvider('orderings')]
    public function test_new_report_notification_remains_unread_in_both_bulk_orderings(bool $producerFirst): void
    {
        $this->network();
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $old = SocialNotification::create(['actor_id' => $moderator->id, 'recipient_id' => $recipient->id, 'kind' => 'follow']);
        $report = $this->report($recipient);
        if ($producerFirst) {
            $producer = $this->worker('dismiss', $moderator, $report->id);
            $this->committed($producer);
            $bulk = $this->worker('bulk', $recipient, $old->id);
            $this->committed($bulk);
        } else {
            DB::beginTransaction();
            User::whereKey($recipient->id)->lockForUpdate()->first();
            $producer = $this->worker('dismiss', $moderator, $report->id);
            usleep(100000);
            $this->assertTrue($producer->isRunning());
            app(SocialNotificationService::class)->read($recipient, (string) $old->id, true);
            DB::commit();
            $this->committed($producer);
        }
        $this->assertNotNull($old->fresh()->read_at);
        $this->assertDatabaseHas('social_notifications', ['report_id' => $report->id, 'read_at' => null]);
    }

    public function test_lower_id_commit_delayed_behind_a_higher_other_recipient_id_cannot_advance_own_boundary(): void
    {
        $this->network();
        [$a, $b] = User::factory()->count(2)->create(['role' => 'moderator'])->all();
        [$recipient, $other] = User::factory()->count(2)->create()->all();
        $old = SocialNotification::create(['actor_id' => $a->id, 'recipient_id' => $recipient->id, 'kind' => 'follow']);
        $lowReport = $this->report($recipient);
        $highReport = $this->report($other);
        DB::beginTransaction();
        app(ModerationService::class)->dismiss($a, $lowReport->id, null);
        $low = SocialNotification::where('report_id', $lowReport->id)->firstOrFail();
        $observer = $this->worker('count', $recipient, 0);
        $this->committed($observer);
        $this->assertStringContainsString('boundary:'.$old->id, $observer->getOutput());
        $higher = $this->worker('dismiss', $b, $highReport->id);
        $this->committed($higher);
        $bulk = $this->worker('bulk', $recipient, $old->id);
        usleep(100000);
        $this->assertTrue($bulk->isRunning());
        DB::commit();
        $this->committed($bulk);
        $high = SocialNotification::where('report_id', $highReport->id)->firstOrFail();
        $this->assertGreaterThan($low->id, $high->id);
        $this->assertNull($low->fresh()->read_at);
        $this->assertNull($high->read_at);
        $this->assertNotNull($old->fresh()->read_at);
    }

    #[DataProvider('orderings')]
    public function test_recipient_deletion_before_or_after_generation_never_leaves_orphans(bool $deleteFirst): void
    {
        $this->network();
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $report = $this->report($recipient);
        if ($deleteFirst) {
            DB::beginTransaction();
            User::whereKey($recipient->id)->lockForUpdate()->first();
            $worker = $this->worker('dismiss', $moderator, $report->id);
            usleep(100000);
            $this->assertTrue($worker->isRunning());
            $recipient->delete();
            DB::commit();
            $this->committed($worker);
        } else {
            $worker = $this->worker('dismiss', $moderator, $report->id);
            $this->committed($worker);
            $this->assertDatabaseCount('social_notifications', 1);
            $recipient->delete();
        }
        $this->assertNull($report->fresh()->reporter_id);
        $this->assertSame('dismissed', $report->fresh()->status);
        $this->assertDatabaseCount('social_notifications', 0);
    }
}

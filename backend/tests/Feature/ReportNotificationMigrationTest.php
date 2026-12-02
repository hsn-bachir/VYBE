<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MigrationTestCase;

class ReportNotificationMigrationTest extends MigrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_02_000001_add_movie_night_sources_to_social_notifications.php'))->down();
    }

    private function migration(): object
    {
        return require database_path('migrations/2026_11_29_000001_add_report_source_to_social_notifications.php');
    }

    private function report(User $recipient): Report
    {
        return Report::create(['reporter_id' => $recipient->id, 'target_type' => 'review', 'target_id' => 999, 'reason' => 'spam', 'status' => 'dismissed']);
    }

    public function test_upgrade_and_guarded_rollback_preserve_followers_and_sequence_without_backfill(): void
    {
        $migration = $this->migration();
        $migration->down();
        [$a, $b] = User::factory()->count(2)->create()->all();
        $id = DB::table('social_notifications')->insertGetId(['actor_id' => $a->id, 'recipient_id' => $b->id, 'kind' => 'follow', 'created_at' => '2026-01-02 03:04:05', 'read_at' => '2026-02-03 04:05:06']);
        $high = DB::table('social_notifications')->insertGetId(['actor_id' => $b->id, 'recipient_id' => $a->id, 'kind' => 'follow']);
        DB::table('social_notifications')->where('id', $high)->delete();
        $before = (array) DB::table('social_notifications')->where('id', $id)->first();
        $report = $this->report($b);
        $migration->up();
        $after = (array) DB::table('social_notifications')->where('id', $id)->first();
        unset($after['report_id']);
        $this->assertSame($before, $after);
        $this->assertDatabaseCount('social_notifications', 1);
        $indexes = collect(Schema::getIndexes('social_notifications'))->keyBy('name');
        $this->assertSame(['report_id', 'recipient_id', 'kind'], $indexes['social_notifications_report_unique']['columns']);
        $this->assertTrue($indexes['social_notifications_report_unique']['unique']);
        $this->assertArrayHasKey('social_notifications_history', $indexes);
        $this->assertArrayHasKey('social_notifications_unread', $indexes);
        $this->assertCount(3, Schema::getForeignKeys('social_notifications'));
        $system = DB::table('social_notifications')->insertGetId(['actor_id' => null, 'recipient_id' => $b->id, 'kind' => 'report_reviewed', 'report_id' => $report->id]);
        $this->assertGreaterThan($high, $system);
        try {
            $migration->down();
            $this->fail('Rollback must refuse system history.');
        } catch (\RuntimeException $error) {
            $this->assertStringContainsString('forward recovery', $error->getMessage());
        }
        $this->assertDatabaseHas('social_notifications', ['id' => $system]);
        DB::table('social_notifications')->where('id', $system)->delete();
        $migration->down();
        $this->assertSame($before, (array) DB::table('social_notifications')->where('id', $id)->first());
        $migration->up();
        $next = DB::table('social_notifications')->insertGetId(['actor_id' => null, 'recipient_id' => $b->id, 'kind' => 'report_reviewed', 'report_id' => $report->id]);
        $this->assertGreaterThan($system, $next);
        $a->delete();
        $this->assertDatabaseMissing('social_notifications', ['id' => $id]);
        $this->assertDatabaseHas('social_notifications', ['id' => $next]);
        $b->delete();
        $this->assertDatabaseCount('social_notifications', 0);
        $this->assertNull($report->fresh()->reporter_id);
    }

    public static function invalid(): array
    {
        return [['duplicate'], ['missing_report'], ['unknown_kind'], ['wrong_shape']];
    }

    #[DataProvider('invalid')]
    public function test_constraints(string $case): void
    {
        $recipient = User::factory()->create();
        $report = $this->report($recipient);
        $row = ['actor_id' => null, 'recipient_id' => $recipient->id, 'kind' => 'report_reviewed', 'report_id' => $report->id];
        if ($case === 'wrong_shape' && DB::getDriverName() === 'mysql') {
            // MySQL cannot CHECK cascading FK source columns; internal writer validation is covered separately.
            $this->assertSame('YES', DB::selectOne("SELECT IS_NULLABLE FROM information_schema.columns WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'social_notifications' AND COLUMN_NAME = 'actor_id'")->IS_NULLABLE);

            return;
        }
        if ($case === 'duplicate') {
            DB::table('social_notifications')->insert($row);
        } elseif ($case === 'missing_report') {
            $row['report_id'] = 2147483647;
        } elseif ($case === 'unknown_kind') {
            $row['kind'] = 'movie_night';
        } else {
            $row['actor_id'] = $recipient->id;
        }
        $this->expectException(QueryException::class);
        DB::table('social_notifications')->insert($row);
    }
}

<?php

namespace Tests\Feature;

use App\Models\MovieNight;
use App\Models\MovieNightInvitation;
use App\Models\Report;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\MigrationTestCase;

class MovieNightNotificationMigrationTest extends MigrationTestCase
{
    private function migration(): object
    {
        return require database_path('migrations/2026_12_02_000001_add_movie_night_sources_to_social_notifications.php');
    }

    public function test_upgrade_preserves_follow_report_history_and_sequence_without_backfill(): void
    {
        $migration = $this->migration();
        $migration->down();
        [$actor, $recipient] = User::factory()->count(2)->create()->all();
        $report = Report::create(['reporter_id' => $recipient->id, 'target_type' => 'review', 'target_id' => 999, 'reason' => 'spam', 'status' => 'dismissed']);
        $base = ['recipient_id' => $recipient->id, 'created_at' => '2026-01-01 12:00:00', 'read_at' => '2026-01-02 12:00:00'];
        DB::table('social_notifications')->insert($base + ['actor_id' => $actor->id, 'kind' => 'follow']);
        DB::table('social_notifications')->insert($base + ['actor_id' => null, 'report_id' => $report->id, 'kind' => 'report_reviewed']);
        $deleted = DB::table('social_notifications')->insertGetId(array_replace($base, ['actor_id' => $recipient->id, 'recipient_id' => $actor->id, 'kind' => 'follow']));
        DB::table('social_notifications')->where('id', $deleted)->delete();
        $before = DB::table('social_notifications')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
        $migration->up();
        $this->assertTrue(Schema::hasColumns('social_notifications', ['movie_night_id', 'movie_night_invitation_id', 'movie_night_event_sequence']));
        $this->assertTrue(Schema::hasColumn('movie_nights', 'notification_sequence'));
        foreach ($before as $row) {
            $this->assertDatabaseHas('social_notifications', $row);
        }
        $this->assertDatabaseCount('social_notifications', 2);
        $next = DB::table('social_notifications')->insertGetId(array_replace($base, ['actor_id' => $recipient->id, 'recipient_id' => $actor->id, 'kind' => 'follow']));
        $this->assertGreaterThan($deleted, $next);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('movie_nights', 'notification_sequence'));
        $migration->up();
        $this->assertDatabaseCount('social_notifications', 3);
    }

    private function source(): array
    {
        [$host, $recipient] = User::factory()->count(2)->create()->all();
        $night = new MovieNight(['title' => 'Migration fixture', 'starts_at' => now()->addDay(), 'timezone' => 'UTC']);
        $night->host()->associate($host);
        $night->save();
        $invitation = new MovieNightInvitation;
        $invitation->movieNight()->associate($night);
        $invitation->invitedUser()->associate($recipient);
        $invitation->save();
        $row = ['recipient_id' => $recipient->id, 'actor_id' => null, 'kind' => 'movie_night_invitation',
            'movie_night_id' => $night->id, 'movie_night_invitation_id' => $invitation->id, 'movie_night_event_sequence' => 1];

        return [$night, $invitation, $row];
    }

    public function test_event_uniqueness_and_invitation_cascade_are_enforced(): void
    {
        [$night, $invitation, $row] = $this->source();
        DB::table('social_notifications')->insert($row);
        try {
            DB::transaction(fn () => DB::table('social_notifications')->insert($row));
            $this->fail('Duplicate event delivery must fail.');
        } catch (QueryException) {
            $this->assertDatabaseCount('social_notifications', 1);
        }
        DB::table('social_notifications')->insert(array_replace($row, ['movie_night_event_sequence' => 2]));
        $this->assertDatabaseCount('social_notifications', 2);
        $invitation->delete();
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public function test_downgrade_refuses_event_history_before_any_schema_change(): void
    {
        [$night, $invitation, $row] = $this->source();
        DB::table('social_notifications')->insert($row);
        try {
            $this->migration()->down();
            $this->fail('Event history must prevent downgrade.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('forward recovery', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('movie_nights', 'notification_sequence'));
        $this->assertTrue(Schema::hasColumn('social_notifications', 'movie_night_id'));
        $this->assertDatabaseHas('social_notifications', $row);
    }

    public function test_supported_kinds_are_checked_on_every_engine_and_source_shape_where_supported(): void
    {
        [$night, $invitation, $row] = $this->source();
        try {
            DB::transaction(fn () => DB::table('social_notifications')->insert(array_replace($row, ['kind' => 'unknown'])));
            $this->fail('Unsupported kind must fail.');
        } catch (QueryException) {
            $this->assertDatabaseCount('social_notifications', 0);
        }
        if (DB::getDriverName() === 'mysql') {
            // Cascading-FK source columns cannot participate in MySQL CHECKs.
            $this->assertTrue(Schema::hasColumn('social_notifications', 'actor_id'));

            return;
        }
        try {
            DB::transaction(fn () => DB::table('social_notifications')->insert(array_replace($row, ['movie_night_event_sequence' => null])));
            $this->fail('Incomplete source must fail.');
        } catch (QueryException) {
            $this->assertDatabaseCount('social_notifications', 0);
        }
    }
}

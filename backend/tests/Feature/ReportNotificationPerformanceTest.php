<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\User;
use App\Services\ModerationService;
use App\Services\SocialNotificationService;
use Illuminate\Support\Facades\DB;
use Tests\MigrationTestCase;

class ReportNotificationPerformanceTest extends MigrationTestCase
{
    public function test_mixed_source_budgets_and_refreshed_statistics_plans(): void
    {
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $actors = User::factory()->count(150)->create();
        DB::table('reports')->insert(array_map(fn ($id) => ['reporter_id' => $recipient->id, 'target_type' => 'review', 'target_id' => 10000 + $id, 'reason' => 'spam', 'status' => 'dismissed'], range(1, 150)));
        $rows = $actors->map(fn ($actor) => ['actor_id' => $actor->id, 'recipient_id' => $recipient->id, 'kind' => 'follow', 'report_id' => null])->all();
        foreach (DB::table('reports')->pluck('id') as $reportId) {
            $rows[] = ['actor_id' => null, 'recipient_id' => $recipient->id, 'kind' => 'report_reviewed', 'report_id' => $reportId];
        }
        DB::table('social_notifications')->insert($rows);
        // MigrationTestCase is autocommit: MySQL ANALYZE cannot break a fixture transaction.
        foreach (['users', 'reports', 'social_notifications'] as $table) {
            DB::statement((DB::getDriverName() === 'mysql' ? 'ANALYZE TABLE ' : 'ANALYZE ').$table);
        }
        $this->actingAs($recipient, 'web');
        DB::enableQueryLog();
        $counts = [];
        foreach (['count' => '/unread-count', 'all' => '?per_page=20', 'social' => '?per_page=20&category=social', 'system' => '?per_page=20&category=system'] as $name => $suffix) {
            DB::flushQueryLog();
            $this->get('/api/v1/me/notifications'.$suffix)->assertOk();
            $queries = array_values(array_filter(DB::getQueryLog(), fn ($query) => str_starts_with(strtolower($query['query']), 'select')));
            $counts[$name] = count($queries);
            $this->assertSame($name === 'count' ? 3 : 4, count($queries));
            $last = $queries[array_key_last($queries)];
            $plan = DB::select((DB::getDriverName() === 'sqlite' ? 'EXPLAIN QUERY PLAN ' : 'EXPLAIN ').$last['query'], $last['bindings']);
            $this->assertNotEmpty($plan);
            fwrite(STDOUT, "\nreport_notification_plan ".DB::getDriverName()." $name ".json_encode($plan)."\n");
        }
        DB::flushQueryLog();
        $this->patch('/api/v1/me/notifications/1/read')->assertNoContent();
        $counts['read'] = count(DB::getQueryLog());
        $this->assertSame(4, $counts['read']);
        DB::flushQueryLog();
        $this->patchJson('/api/v1/me/notifications/read-all', ['through_id' => '300'])->assertNoContent();
        $counts['bulk'] = count(DB::getQueryLog());
        $this->assertSame(3, $counts['bulk']);
        foreach (['dismiss', 'resolve'] as $action) {
            $review = $actors[$action === 'dismiss' ? 0 : 1]->reviews()->create(['tmdb_id' => 550, 'body' => 'Performance fixture.', 'contains_spoilers' => false]);
            $report = Report::create(['reporter_id' => $recipient->id, 'target_type' => 'review', 'target_id' => $review->id, 'reason' => 'spam', 'status' => 'pending']);
            DB::flushQueryLog();
            if ($action === 'dismiss') {
                app(ModerationService::class)->dismiss($moderator, $report->id, null);
            } else {
                app(ModerationService::class)->resolve($moderator, $report->id, 'hide', null);
            }
            $counts[$action] = count(DB::getQueryLog());
            // Hiding also removes the M6 sentiment projection for the review.
            $this->assertSame($action === 'dismiss' ? 12 : 16, $counts[$action]);
        }
        DB::disableQueryLog();
        fwrite(STDOUT, 'report_notification_sql '.json_encode($counts)."\n");
        $this->assertSame(2, app(SocialNotificationService::class)->unread($recipient)['unread_count']);
    }
}

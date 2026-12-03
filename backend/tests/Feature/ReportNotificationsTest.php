<?php

namespace Tests\Feature;

use App\Models\Report;
use App\Models\SocialNotification;
use App\Models\User;
use App\Services\ModerationService;
use App\Services\SocialNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class ReportNotificationsTest extends TestCase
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

    private function report(User $reporter): Report
    {
        $review = User::factory()->create()->reviews()->create(['tmdb_id' => 550, 'body' => 'Private reported text.', 'contains_spoilers' => false]);

        return Report::create(['reporter_id' => $reporter->id, 'target_type' => 'review', 'target_id' => $review->id, 'reason' => 'spam', 'status' => 'pending']);
    }

    private function close(User $moderator, Report $report, string $action): void
    {
        if ($action === 'dismiss') {
            app(ModerationService::class)->dismiss($moderator, $report->id, 'Private moderation reason.');
        } else {
            app(ModerationService::class)->resolve($moderator, $report->id, $action, 'Private moderation reason.');
        }
    }

    public static function actions(): array
    {
        return [['hide'], ['spoiler'], ['dismiss']];
    }

    #[DataProvider('actions')]
    public function test_genuine_close_is_atomic_deduplicated_and_exactly_private(string $action): void
    {
        $recipient = User::factory()->create(['account_status' => 'restricted']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $report = $this->report($recipient);
        $this->close($moderator, $report, $action);
        $original = SocialNotification::sole()->getAttributes();
        $this->assertNull($original['actor_id']);
        $this->assertSame($report->id, $original['report_id']);
        $this->assertDatabaseCount('administrative_actions', 1);
        $this->close($moderator, $report, $action);
        $this->assertSame($original, SocialNotification::sole()->getAttributes());
        $this->assertDatabaseCount('administrative_actions', 1);
        $this->actingAs($recipient, 'web');
        $response = $this->get(self::URL)->assertOk()->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame(['id', 'kind', 'created_at', 'read_at'], array_keys($response->json('data.0')));
        $response->assertJsonPath('data.0.kind', 'report_reviewed')->assertJsonPath('data.0.read_at', null);
        foreach (['actor', 'report_id', 'reason', 'resolved_by', 'resolution_action', 'resolution_note', 'review'] as $field) {
            $response->assertJsonMissingPath('data.0.'.$field);
        }
        $response->assertDontSee('Private');
        $this->get(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 1);
        $this->patch(self::URL.'/'.$original['id'].'/read')->assertNoContent();
        $timestamp = SocialNotification::sole()->read_at;
        $this->patch(self::URL.'/'.$original['id'].'/read')->assertNoContent();
        $this->assertSame($timestamp, SocialNotification::sole()->read_at);
    }

    #[DataProvider('actions')]
    public function test_notification_failure_rolls_back_review_report_and_audit(string $action): void
    {
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $report = $this->report($recipient);
        $before = $report->review->getAttributes();
        $this->mock(SocialNotificationService::class)->shouldReceive('recordReportReviewed')->once()->andThrow(new RuntimeException('Injected persistence failure.'));
        try {
            $this->close($moderator, $report, $action);
            $this->fail('Failure must propagate.');
        } catch (RuntimeException $error) {
            $this->assertSame('Injected persistence failure.', $error->getMessage());
        }
        $this->assertSame('pending', $report->fresh()->status);
        $this->assertSame($before, $report->review->fresh()->getAttributes());
        $this->assertDatabaseCount('administrative_actions', 0);
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public static function ineligible(): array
    {
        return [['account_status', 'banned'], ['account_status', 'deactivated'], ['email_verified_at', null], ['invitation_pending', true]];
    }

    #[DataProvider('ineligible')]
    public function test_ineligible_at_transition_never_receives_later_backfill(string $field, mixed $value): void
    {
        $recipient = User::factory()->create()->fresh();
        $original = $recipient->getRawOriginal($field);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $report = $this->report($recipient);
        DB::table('users')->where('id', $recipient->id)->update([$field => $value]);
        $this->close($moderator, $report, 'dismiss');
        $this->assertSame('dismissed', $report->fresh()->status);
        $this->assertDatabaseCount('social_notifications', 0);
        DB::table('users')->where('id', $recipient->id)->update([$field => $original]);
        $this->close($moderator, $report, 'dismiss');
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public function test_multiple_reports_have_independent_notifications_without_exposing_moderator_or_review(): void
    {
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $first = $this->report($recipient);
        $second = $this->report($recipient);
        $this->close($moderator, $first, 'hide');
        $this->close($moderator, $second, 'dismiss');
        $first->review->delete();
        DB::table('users')->where('id', $moderator->id)->update(['account_status' => 'banned']);
        $this->actingAs($recipient, 'web')->get(self::URL)->assertOk()->assertJsonCount(2, 'data')->assertDontSee($moderator->username);
        $this->get(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 2);
    }

    public function test_source_ownership_status_and_deletion_are_consistent_across_reads_and_writes(): void
    {
        $recipient = User::factory()->create();
        $other = User::factory()->create(['role' => 'admin']);
        $moderator = User::factory()->create(['role' => 'moderator']);
        $report = $this->report($recipient);
        $this->close($moderator, $report, 'dismiss');
        $n = SocialNotification::sole();
        $this->actingAs($other, 'web')->patch(self::URL.'/'.$n->id.'/read')->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        $this->app['auth']->forgetGuards();
        $this->actingAs($recipient, 'web');
        foreach ([['reporter_id' => $other->id], ['reporter_id' => $recipient->id, 'status' => 'pending']] as $change) {
            DB::table('reports')->where('id', $report->id)->update($change);
            $this->get(self::URL)->assertOk()->assertJsonCount(0, 'data');
            $this->get(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 0);
            $this->patch(self::URL.'/'.$n->id.'/read')->assertNotFound();
            $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $n->id])->assertNoContent();
            $this->assertNull($n->fresh()->read_at);
        }
        DB::table('reports')->where('id', $report->id)->update(['status' => 'dismissed']);
        $this->get(self::URL)->assertJsonCount(1, 'data');
        $report->delete();
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public function test_categories_filter_before_keyset_pagination_but_count_boundary_and_bulk_stay_global(): void
    {
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $this->close($moderator, $this->report($recipient), 'dismiss');
        $system = SocialNotification::sole();
        $follow = SocialNotification::create(['recipient_id' => $recipient->id, 'actor_id' => User::factory()->create()->id, 'kind' => 'follow']);
        $this->actingAs($recipient, 'web');
        $this->get(self::URL.'?per_page=1&category=system')->assertOk()->assertJsonPath('data.0.id', (string) $system->id)->assertJsonPath('meta.read_through_id', (string) $follow->id)->assertJsonPath('meta.next_before_id', null);
        $this->get(self::URL.'?category=social')->assertJsonCount(1, 'data')->assertJsonPath('data.0.kind', 'follow');
        $this->get(self::URL.'?category=all')->assertJsonCount(2, 'data');
        $this->get(self::URL.'/unread-count')->assertJsonPath('data.unread_count', 2);
        $this->patchJson(self::URL.'/read-all', ['through_id' => (string) $follow->id])->assertNoContent();
        $this->assertSame(0, SocialNotification::whereNull('read_at')->count());
        foreach (['category=movie_nights', 'category[]=system', 'category=', 'category=System'] as $query) {
            $this->get(self::URL.'?'.$query)->assertUnprocessable();
        }
        $this->get(self::URL.'/unread-count?category=system')->assertUnprocessable();
    }

    public function test_closed_historical_null_reporters_failed_actions_and_restricted_moderators_do_not_notify(): void
    {
        $recipient = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $report = $this->report($recipient);
        $report->update(['status' => 'dismissed']);
        $this->close($moderator, $report, 'dismiss');
        $this->assertDatabaseCount('social_notifications', 0);
        $nullOwner = $this->report($recipient);
        $nullOwner->update(['reporter_id' => null]);
        $this->close($moderator, $nullOwner, 'dismiss');
        $this->assertDatabaseCount('social_notifications', 0);
        $pending = $this->report($recipient);
        $pending->review->delete();
        try {
            $this->close($moderator, $pending, 'hide');
            $this->fail('Missing source must conflict.');
        } catch (HttpResponseException) {
        }
        $this->assertSame('pending', $pending->fresh()->status);
        $restricted = User::factory()->create(['role' => 'moderator', 'account_status' => 'restricted']);
        try {
            $this->close($restricted, $pending, 'dismiss');
            $this->fail('Restricted moderator must be denied.');
        } catch (HttpResponseException) {
        }
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public function test_internal_writer_refuses_unclosed_or_wrong_owner_sources(): void
    {
        $recipient = User::factory()->create();
        $other = User::factory()->create();
        $report = $this->report($recipient);
        $this->expectException(\LogicException::class);
        app(SocialNotificationService::class)->recordReportReviewed($report, $other);
    }
}

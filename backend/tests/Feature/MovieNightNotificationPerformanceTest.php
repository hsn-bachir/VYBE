<?php

namespace Tests\Feature;

use App\Enums\MovieNightRsvp;
use App\Models\MovieNight;
use App\Models\MovieNightInvitation;
use App\Models\User;
use App\Services\SocialNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MovieNightNotificationPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_movie_history_count_and_reads_keep_bounded_statements_without_provider_calls(): void
    {
        Http::preventStrayRequests();
        [$host, $viewer] = User::factory()->count(2)->create()->all();
        $night = new MovieNight(['title' => 'SQL fixture', 'starts_at' => now()->addDay(), 'timezone' => 'UTC']);
        $night->host()->associate($host);
        $night->forceFill(['notification_sequence' => 150])->save();
        $invitation = new MovieNightInvitation(['rsvp_status' => MovieNightRsvp::Accepted]);
        $invitation->movieNight()->associate($night);
        $invitation->invitedUser()->associate($viewer);
        $invitation->save();
        $rows = [];
        foreach (range(1, 150) as $sequence) {
            $rows[] = ['recipient_id' => $viewer->id, 'actor_id' => null, 'kind' => 'movie_night_rescheduled',
                'movie_night_id' => $night->id, 'movie_night_event_sequence' => $sequence, 'created_at' => now()];
        }
        DB::table('social_notifications')->insert($rows);
        $service = app(SocialNotificationService::class);
        $measure = function (callable $operation, int $budget) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            try {
                $result = $operation();
                $this->assertCount($budget, DB::getQueryLog());

                return $result;
            } finally {
                DB::disableQueryLog();
            }
        };
        $count = $measure(fn () => $service->unread($viewer), 2);
        $this->assertSame(150, $count['unread_count']);
        foreach (['all', 'system'] as $category) {
            $page = $measure(fn () => $service->history($viewer, 20, null, $category), 3);
            $this->assertCount(20, $page['entries']);
            $this->assertNotNull($page['meta']['next_before_id']);
        }
        $this->assertCount(0, $service->history($viewer, 20, null, 'social')['entries']);
        $measure(fn () => $service->read($viewer, $count['read_through_id']), 3);
        $measure(fn () => $service->read($viewer, $count['read_through_id'], true), 2);
        $this->assertSame(0, $service->unread($viewer)['unread_count']);
        Http::assertNothingSent();
    }
}

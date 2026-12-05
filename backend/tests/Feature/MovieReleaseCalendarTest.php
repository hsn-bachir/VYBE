<?php

namespace Tests\Feature;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MovieReleaseCalendarTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-11-27 12:34:56 UTC');
        config([
            'app.frontend_url' => 'http://localhost:5173',
            'movie_catalog.url' => 'http://catalog.test',
            'movie_catalog.token' => 'server-only-test-token',
        ]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function detail(?string $releaseDate = '2026-12-31', string $title = 'Café Cinema'): array
    {
        return ['data' => [
            'tmdb_id' => 27205, 'title' => $title, 'original_title' => null, 'overview' => null,
            'poster_path' => null, 'backdrop_path' => null, 'release_date' => $releaseDate,
            'runtime' => 120, 'original_language' => 'en', 'genres' => [],
            'tmdb_rating' => 8.4, 'tmdb_vote_count' => 100,
        ], 'meta' => ['stale' => false]];
    }

    private function fakeDetail(?string $releaseDate = '2026-12-31', string $title = 'Café Cinema'): void
    {
        Http::fake(['*' => Http::response($this->detail($releaseDate, $title))]);
    }

    public function test_future_release_download_is_rfc_5545_calendar_with_safe_headers(): void
    {
        $this->fakeDetail();
        $response = $this->get('/api/v1/movies/27205/calendar.ics')->assertOk()
            ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')
            ->assertHeader('Content-Disposition', 'attachment; filename="vybe-movie-27205-release.ics"')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $calendar = $response->content();
        $unfolded = preg_replace("/\r\n[ \t]/", '', $calendar);
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\nVERSION:2.0\r\n", $unfolded);
        $this->assertStringContainsString("DTSTAMP:20261127T123456Z\r\n", $unfolded);
        $this->assertStringContainsString("DTSTART;VALUE=DATE:20261231\r\nDTEND;VALUE=DATE:20270101\r\n", $unfolded);
        $this->assertStringContainsString("SUMMARY:Movie release: Café Cinema\r\n", $unfolded);
        $this->assertStringContainsString("URL:http://localhost:5173/movies/27205\r\n", $unfolded);
        $this->assertStringContainsString('Movie metadata and imagery are provided by TMDB.', $unfolded);
        $this->assertStringEndsWith("END:VCALENDAR\r\n", $calendar);
        $this->assertDoesNotMatchRegularExpression('/(?<!\r)\n/', $calendar);
        foreach (explode("\r\n", rtrim($calendar, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
        Http::assertSent(fn ($request) => $request->url() === 'http://catalog.test/api/internal/v1/movies/27205'
            && $request->hasHeader('X-VYBE-Service-Token', 'server-only-test-token')
            && ! $request->hasHeader('Authorization') && ! $request->hasHeader('Cookie'));
    }

    public function test_uid_is_stable_and_does_not_contain_user_data(): void
    {
        $this->fakeDetail();
        $first = $this->get('/api/v1/movies/27205/calendar.ics')->content();
        Carbon::setTestNow('2026-11-28 12:34:56 UTC');
        $second = $this->get('/api/v1/movies/27205/calendar.ics')->content();
        preg_match('/^UID:(.+)$/m', str_replace("\r", '', $first), $firstUid);
        preg_match('/^UID:(.+)$/m', str_replace("\r", '', $second), $secondUid);
        $this->assertSame($firstUid[1], $secondUid[1]);
        $this->assertDoesNotMatchRegularExpression('/email|user|token|firebase/i', $firstUid[1]);
    }

    public function test_unicode_text_is_folded_without_splitting_and_injection_is_escaped(): void
    {
        $title = str_repeat('Cinéma très long 🎬 ', 8)."; finale,\r\nATTENDEE:mailto:private@example.test\\";
        $this->fakeDetail('2026-12-31', $title);
        $calendar = $this->get('/api/v1/movies/27205/calendar.ics')->assertOk()->content();
        $unfolded = preg_replace("/\r\n[ \t]/", '', $calendar);
        $this->assertStringContainsString('SUMMARY:Movie release: Cinéma très long 🎬', $unfolded);
        $this->assertStringContainsString('\\; finale\\,\\nATTENDEE:mailto:private@example.test\\\\', $unfolded);
        $this->assertStringNotContainsString("\r\nATTENDEE", $calendar);
        $this->assertTrue(mb_check_encoding($calendar, 'UTF-8'));
        foreach (explode("\r\n", rtrim($calendar, "\r\n")) as $line) {
            $this->assertLessThanOrEqual(75, strlen($line));
        }
    }

    public function test_missing_today_and_past_release_dates_are_unavailable(): void
    {
        foreach ([null, '2026-11-27', '2026-11-26'] as $date) {
            $this->fakeDetail($date);
            $this->getJson('/api/v1/movies/27205/calendar.ics')->assertStatus(409)->assertExactJson([
                'message' => 'This movie does not have a future release date.',
                'code' => 'RELEASE_CALENDAR_UNAVAILABLE',
            ])->assertHeader('Cache-Control', 'no-store, private');
        }
    }

    public function test_invalid_identifier_does_not_call_catalog(): void
    {
        Http::fake();
        $this->getJson('/api/v1/movies/not-a-movie/calendar.ics')->assertUnprocessable();
        Http::assertNothingSent();
    }

    public function test_catalog_not_found_is_safe(): void
    {
        Http::fake(['*' => Http::response(['message' => 'private upstream detail', 'code' => 'MOVIE_NOT_FOUND'], 404)]);
        $this->getJson('/api/v1/movies/27205/calendar.ics')->assertNotFound()
            ->assertExactJson(['message' => 'Movie not found', 'code' => 'MOVIE_NOT_FOUND']);
    }

    public function test_catalog_failure_is_safe(): void
    {
        Http::fake(['*' => Http::response(['secret' => 'private upstream detail'], 503)]);
        $this->getJson('/api/v1/movies/27205/calendar.ics')->assertStatus(503)
            ->assertExactJson(['message' => 'Movie service unavailable', 'code' => 'UPSTREAM_UNAVAILABLE']);
    }

    public function test_malformed_catalog_date_is_a_safe_service_failure(): void
    {
        $this->fakeDetail('2026-02-30');
        $this->getJson('/api/v1/movies/27205/calendar.ics')->assertStatus(503)
            ->assertExactJson(['message' => 'Movie service unavailable', 'code' => 'UPSTREAM_UNAVAILABLE']);
    }

    public function test_calendar_download_is_throttled(): void
    {
        $this->fakeDetail();
        for ($request = 1; $request <= 120; $request++) {
            $this->get('/api/v1/movies/27205/calendar.ics')->assertOk();
        }
        $this->getJson('/api/v1/movies/27205/calendar.ics')->assertTooManyRequests()->assertHeader('Retry-After');
        Http::assertSentCount(120);
    }
}

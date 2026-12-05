<?php

namespace Tests\Feature;

use App\Jobs\AnalyzeReviewSentiment;
use App\Models\Review;
use App\Models\ReviewSentiment;
use App\Models\User;
use App\Services\AzureReviewSentiment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class ReviewSentimentTest extends TestCase
{
    use RefreshDatabase;

    private const REQUEST_ID = '11111111-1111-4111-8111-111111111111';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.azure_language.endpoint' => 'https://test.cognitiveservices.azure.com',
            'services.azure_language.key' => 'fake-test-key', 'services.azure_language.api_version' => '2025-11-01']);
        Http::preventStrayRequests();
    }

    private function review(User $user, string $body = 'An excellent film'): Review
    {
        return $user->reviews()->create(['tmdb_id' => 550, 'body' => $body]);
    }

    private function response(string $label = 'positive', array $scores = ['positive' => 0.9, 'neutral' => 0.06, 'negative' => 0.04]): array
    {
        return ['kind' => 'SentimentAnalysisResults', 'results' => ['documents' => [[
            'id' => '1', 'sentiment' => $label, 'confidenceScores' => $scores,
        ]], 'errors' => [], 'modelVersion' => '2025-11-01']];
    }

    private function consentPayload(Review $review, string $language = 'en'): array
    {
        return ['consent' => true, 'acknowledgement' => 'send-my-current-review-to-azure',
            'body_fingerprint' => hash('sha256', $review->body), 'language' => $language];
    }

    public function test_no_review_text_is_sent_without_explicit_owner_consent(): void
    {
        $review = $this->review(User::factory()->create());
        $this->getJson('/api/v1/movies/550/sentiment')->assertOk()
            ->assertExactJson(['data' => ['counts' => null, 'coverage' => ['eligible' => 1, 'analyzed' => 0]]]);
        $this->postJson('/api/v1/me/reviews/550/sentiment-consent', $this->consentPayload($review))->assertUnauthorized();
        $this->actingAs(User::factory()->create(), 'web')->postJson('/api/v1/me/reviews/550/sentiment-consent', $this->consentPayload($review))->assertNotFound();
        $this->assertDatabaseCount('review_sentiments', 0);
        Http::assertNothingSent();
        $this->assertNotNull($review);
    }

    public function test_consent_validation_idempotence_and_private_status(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $review = $this->review($user);
        $this->actingAs($user, 'web');
        $path = '/api/v1/me/reviews/550/sentiment-consent';
        $this->postJson($path, [])->assertUnprocessable();
        $this->postJson($path, ['consent' => false])->assertUnprocessable();
        $this->postJson($path, $this->consentPayload($review) + ['body' => 'new'])->assertUnprocessable();
        $this->postJson($path, ['consent' => true])->assertUnprocessable();
        $this->postJson($path, $this->consentPayload($review, 'xx'))->assertUnprocessable();
        $this->postJson($path, ['consent' => true, 'acknowledgement' => 'send-my-current-review-to-azure',
            'body_fingerprint' => str_repeat('a', 64), 'language' => 'en'])->assertConflict();
        $this->postJson($path, $this->consentPayload($review))->assertOk()->assertJsonPath('data.status', 'pending');
        $this->postJson($path, $this->consentPayload($review))->assertOk();
        $this->assertDatabaseCount('review_sentiments', 1);
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'body_sha256' => hash('sha256', $review->body)]);
        $this->getJson('/api/v1/me/reviews/550/sentiment')->assertJsonPath('data.status', 'pending')
            ->assertJsonPath('data.body_fingerprint', hash('sha256', $review->body));
        Http::assertNothingSent();
    }

    public function test_job_classifies_multilingual_and_mixed_without_exposing_body_in_queue(): void
    {
        $user = User::factory()->create();
        $review = $this->review($user, 'C’était magnifique');
        $fingerprint = hash('sha256', $review->body);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => $fingerprint, 'request_id' => self::REQUEST_ID, 'status' => 'pending', 'consented_at' => now()]);
        Http::fake(['*' => Http::response($this->response())]);
        (new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'fr'))->handle(app(AzureReviewSentiment::class));
        Http::assertSent(fn ($request) => $request['analysisInput']['documents'][0]['language'] === 'fr'
            && $request['analysisInput']['documents'][0]['text'] === 'C’était magnifique');
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'analyzed', 'label' => 'positive']);
        $this->getJson('/api/v1/movies/550/sentiment')->assertExactJson([
            'data' => ['counts' => null, 'coverage' => ['eligible' => 1, 'analyzed' => 1]],
        ]);
        $this->assertStringNotContainsString($review->body, serialize(new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'fr')));
    }

    public function test_mixed_low_confidence_and_provider_errors_are_distinct(): void
    {
        $client = app(AzureReviewSentiment::class);
        Http::fake(['*' => Http::sequence()->push($this->response('mixed', ['positive' => 0.5, 'neutral' => 0.1, 'negative' => 0.4]))
            ->push($this->response('neutral', ['positive' => 0.33, 'neutral' => 0.34, 'negative' => 0.33]))
            ->push([], 429)]);
        $this->assertSame('mixed', $client->analyze('Good and bad', 'en')['status']);
        $this->assertSame('low_confidence', $client->analyze('Maybe', 'en')['status']);
        $this->expectException(\RuntimeException::class);
        $client->analyze('Rate limited', 'en');
    }

    public function test_stale_hidden_and_deleted_reviews_are_never_sent_or_counted(): void
    {
        $user = User::factory()->create();
        $review = $this->review($user);
        $fingerprint = hash('sha256', $review->body);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => $fingerprint, 'request_id' => self::REQUEST_ID, 'status' => 'pending', 'consented_at' => now()]);
        $review->update(['body' => 'Rewritten']);
        (new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'en'))->handle(app(AzureReviewSentiment::class));
        Http::assertNothingSent();
        $review->visibility = 'hidden';
        $review->save();
        $this->getJson('/api/v1/movies/550/sentiment')->assertJsonPath('data.coverage.eligible', 0);
        $review->delete();
        $this->assertDatabaseCount('review_sentiments', 0);
    }

    public function test_body_edit_revokes_consent_and_old_analysis_is_excluded(): void
    {
        $user = User::factory()->create();
        $review = $this->review($user);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => hash('sha256', $review->body), 'request_id' => self::REQUEST_ID,
            'status' => 'analyzed', 'label' => 'positive', 'confidence' => 0.9, 'consented_at' => now()]);
        $this->getJson('/api/v1/movies/550/sentiment')->assertJsonPath('data.coverage.analyzed', 1);
        $review->update(['body' => 'Changed my mind']);
        $this->assertDatabaseCount('review_sentiments', 0);
        $this->getJson('/api/v1/movies/550/sentiment')->assertExactJson([
            'data' => ['counts' => null, 'coverage' => ['eligible' => 1, 'analyzed' => 0]],
        ]);
        $this->actingAs($user, 'web')->getJson('/api/v1/me/reviews/550/sentiment')->assertJsonPath('data.status', 'awaiting_consent');
    }

    public function test_owner_can_withdraw_without_deleting_review_or_leaving_a_valid_queue_attempt(): void
    {
        Queue::fake();
        $owner = User::factory()->create();
        $review = $this->review($owner);
        $consent = '/api/v1/me/reviews/550/sentiment-consent';
        $this->actingAs($owner, 'web')->postJson($consent, $this->consentPayload($review))->assertOk();
        $row = ReviewSentiment::query()->sole();
        Auth::forgetGuards();
        $this->actingAs(User::factory()->create(), 'web')->deleteJson($consent)->assertNotFound();
        $this->assertDatabaseCount('review_sentiments', 1);
        Auth::forgetGuards();
        $this->actingAs($owner, 'web')->deleteJson($consent)->assertJsonPath('data.status', 'awaiting_consent');
        $this->deleteJson($consent)->assertOk();
        (new AnalyzeReviewSentiment($review->id, $row->body_sha256, $row->request_id, 'en'))->handle(app(AzureReviewSentiment::class));
        Http::assertNothingSent();
        $this->assertDatabaseCount('review_sentiments', 0);
        $this->assertDatabaseHas('reviews', ['id' => $review->id, 'visibility' => 'visible']);
    }

    public function test_provider_rejection_is_unsupported_and_exhausted_failure_is_separate(): void
    {
        $review = $this->review(User::factory()->create());
        $fingerprint = hash('sha256', $review->body);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => $fingerprint, 'request_id' => self::REQUEST_ID, 'status' => 'pending', 'consented_at' => now()]);
        Http::fake(['*' => Http::response(['kind' => 'SentimentAnalysisResults', 'results' => ['documents' => [],
            'errors' => [['id' => '1', 'error' => ['code' => 'InvalidDocument', 'innererror' => ['code' => 'UnsupportedLanguageCode']]]]]], 200)]);
        $job = new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'en');
        $job->handle(app(AzureReviewSentiment::class));
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'unsupported', 'label' => null]);
        ReviewSentiment::query()->where('review_id', $review->id)->update(['status' => 'pending']);
        $job->failed(new \RuntimeException('fake transport error'));
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'failed']);
    }

    public function test_old_retry_cannot_analyze_a_new_consent_for_identical_text(): void
    {
        $review = $this->review(User::factory()->create());
        $fingerprint = hash('sha256', $review->body);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => $fingerprint,
            'request_id' => '22222222-2222-4222-8222-222222222222', 'status' => 'pending', 'consented_at' => now()]);
        (new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'en'))->handle(app(AzureReviewSentiment::class));
        (new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'en'))->failed(new \RuntimeException('old attempt'));
        Http::assertNothingSent();
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'pending']);
    }

    public function test_mixed_and_low_confidence_count_as_uncertain_not_neutral(): void
    {
        foreach (['mixed', 'low_confidence'] as $status) {
            $review = $this->review(User::factory()->create());
            ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => hash('sha256', $review->body),
                'request_id' => (string) Str::uuid(), 'status' => $status, 'consented_at' => now()]);
        }
        $this->getJson('/api/v1/movies/550/sentiment')->assertExactJson([
            'data' => ['counts' => null, 'coverage' => ['eligible' => 2, 'analyzed' => 2]],
        ]);
        $third = $this->review(User::factory()->create());
        ReviewSentiment::query()->create(['review_id' => $third->id, 'body_sha256' => hash('sha256', $third->body),
            'request_id' => (string) Str::uuid(), 'status' => 'analyzed', 'label' => 'positive', 'consented_at' => now()]);
        $this->review(User::factory()->create()); // Visible, without consent.
        $this->getJson('/api/v1/movies/550/sentiment')->assertExactJson(['data' => [
            'counts' => ['positive' => 1, 'neutral' => 0, 'negative' => 0, 'uncertain' => 2, 'unavailable' => 1],
            'coverage' => ['eligible' => 4, 'analyzed' => 3],
        ]]);
        $third->forceFill(['visibility' => 'hidden'])->save();
        $this->getJson('/api/v1/movies/550/sentiment')->assertExactJson([
            'data' => ['counts' => null, 'coverage' => ['eligible' => 3, 'analyzed' => 2]],
        ]);
        $third->delete();
        $this->getJson('/api/v1/movies/550/sentiment')->assertExactJson([
            'data' => ['counts' => null, 'coverage' => ['eligible' => 3, 'analyzed' => 2]],
        ]);
    }

    public function test_hidden_review_cannot_be_sent_and_endpoint_cannot_target_arbitrary_host(): void
    {
        $user = User::factory()->create();
        $review = $this->review($user);
        $review->visibility = 'hidden';
        $review->save();
        $this->actingAs($user, 'web')->postJson('/api/v1/me/reviews/550/sentiment-consent', $this->consentPayload($review))->assertStatus(409);
        config(['services.azure_language.endpoint' => 'https://example.test']);
        try {
            app(AzureReviewSentiment::class)->analyze('A review', 'en');
            $this->fail('An arbitrary endpoint was accepted.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Sentiment provider is unavailable.', $exception->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_eligible_english_review_is_sent_only_after_consent_and_moves_through_analyzing(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $review = $this->review($user, 'An excellent film with a moving ending.');
        $this->actingAs($user, 'web');
        $this->getJson('/api/v1/me/reviews/550/sentiment')->assertJsonPath('data.status', 'awaiting_consent');
        Http::assertNothingSent();
        $this->postJson('/api/v1/me/reviews/550/sentiment-consent', $this->consentPayload($review))->assertJsonPath('data.status', 'pending');
        $row = ReviewSentiment::query()->where('review_id', $review->id)->firstOrFail();
        Http::fake(function ($request) use ($review) {
            $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'analyzing']);
            $this->assertSame('en', $request['analysisInput']['documents'][0]['language']);

            return Http::response($this->response());
        });
        (new AnalyzeReviewSentiment($review->id, $row->body_sha256, $row->request_id, 'en'))->handle(app(AzureReviewSentiment::class));
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'analyzed', 'label' => 'positive']);
    }

    public function test_legacy_unsupported_result_requires_new_consent_without_changing_the_review(): void
    {
        Queue::fake();
        $user = User::factory()->create();
        $review = $this->review($user);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => hash('sha256', $review->body),
            'request_id' => self::REQUEST_ID, 'status' => 'unsupported', 'consented_at' => now()]);
        $this->actingAs($user, 'web')->getJson('/api/v1/me/reviews/550/sentiment')
            ->assertJsonPath('data.status', 'awaiting_consent')->assertJsonPath('data.previous_attempt_unverified', true);
        Http::assertNothingSent();
        $this->postJson('/api/v1/me/reviews/550/sentiment-consent', $this->consentPayload($review))
            ->assertJsonPath('data.status', 'pending');
        $this->assertDatabaseHas('reviews', ['id' => $review->id, 'body' => $review->body]);
        Http::assertNothingSent();
    }

    public function test_generic_document_error_is_not_mislabeled_unsupported(): void
    {
        Http::fake(['*' => Http::response(['kind' => 'SentimentAnalysisResults', 'results' => ['documents' => [],
            'errors' => [['id' => '1', 'error' => ['code' => 'InvalidDocument']]]]], 200)]);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Sentiment provider returned a document error.');
        app(AzureReviewSentiment::class)->analyze('A valid English review.', 'en');
    }

    public function test_provider_failure_returns_job_to_pending_then_failed_without_touching_review(): void
    {
        $review = $this->review(User::factory()->create());
        $fingerprint = hash('sha256', $review->body);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => $fingerprint,
            'request_id' => self::REQUEST_ID, 'status' => 'pending', 'consented_at' => now()]);
        Http::fake(['*' => Http::response(['kind' => 'SentimentAnalysisResults', 'results' => ['documents' => [],
            'errors' => [['id' => '1', 'error' => ['code' => 'InvalidDocument']]]]], 200)]);
        $job = new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'en');
        try {
            $job->handle(app(AzureReviewSentiment::class));
            $this->fail('Document error was not propagated for bounded retry.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Sentiment provider returned a document error.', $exception->getMessage());
        }
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'pending']);
        $job->failed(new \RuntimeException('fake retry exhaustion'));
        $this->assertDatabaseHas('review_sentiments', ['review_id' => $review->id, 'status' => 'failed']);
        $this->assertDatabaseHas('reviews', ['id' => $review->id, 'body' => $review->body]);
    }

    public function test_hiding_a_review_revokes_queued_consent(): void
    {
        $review = $this->review(User::factory()->create());
        $fingerprint = hash('sha256', $review->body);
        ReviewSentiment::query()->create(['review_id' => $review->id, 'body_sha256' => $fingerprint,
            'request_id' => self::REQUEST_ID, 'status' => 'pending', 'consented_at' => now()]);
        $review->visibility = 'hidden';
        $review->save();
        $this->assertDatabaseCount('review_sentiments', 0);
        (new AnalyzeReviewSentiment($review->id, $fingerprint, self::REQUEST_ID, 'en'))->handle(app(AzureReviewSentiment::class));
        Http::assertNothingSent();
    }
}

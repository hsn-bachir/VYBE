<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\MovieRating;
use App\Models\Review;
use App\Models\SocialActivity;
use App\Models\User;
use App\Services\ActivityPrivacyService;
use App\Services\ActivityService;
use App\Services\CollectionService;
use App\Services\LibraryMetadata;
use App\Services\ModerationService;
use App\Services\RatingService;
use App\Services\ReviewService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ActivityRecordingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $level = DB::transactionLevel();
        $this->mock(LibraryMetadata::class)->shouldReceive('confirm')->andReturnUsing(function () use ($level): void {
            $this->assertSame($level, DB::transactionLevel(), 'Catalog validation must precede the source transaction.');
        });
    }

    protected function tearDown(): void
    {
        try {
            Http::assertNothingSent();
        } finally {
            parent::tearDown();
        }
    }

    private function sharing(User $actor, bool $enabled = true): void
    {
        app(ActivityPrivacyService::class)->update($actor, array_fill_keys(array_values(SocialActivity::PRIVACY_SETTINGS), $enabled));
    }

    private function createSource(User $actor, string $kind, int $movie = 550): Review|MovieRating|Collection
    {
        return match ($kind) {
            'review' => app(ReviewService::class)->create($actor, $movie, ['body' => 'A synthetic review', 'contains_spoilers' => true]),
            'rating' => app(RatingService::class)->put($actor, $movie, 3),
            'collection' => app(CollectionService::class)->create($actor, ['name' => 'Public fixture', 'visibility' => 'public']),
        };
    }

    private function entry(string $kind, int $source): SocialActivity
    {
        return SocialActivity::query()->where('kind', $kind)->where('source_id', $source)->sole();
    }

    public static function kinds(): array
    {
        return [['review'], ['rating'], ['collection']];
    }

    #[DataProvider('kinds')]
    public function test_missing_or_disabled_settings_create_no_activity_or_preferences(string $kind): void
    {
        $actor = User::factory()->create();
        $this->createSource($actor, $kind);
        $this->assertDatabaseCount('user_activity_settings', 0);
        $this->sharing($actor, false);
        $this->createSource($actor, $kind, 551);
        $this->assertDatabaseCount('social_activities', 0);
    }

    #[DataProvider('kinds')]
    public function test_only_the_enabled_category_records_and_source_ids_are_not_movie_ids(string $kind): void
    {
        $actor = User::factory()->create();
        app(ActivityPrivacyService::class)->update($actor, [SocialActivity::PRIVACY_SETTINGS[$kind] => true]);
        $sources = [];
        foreach (['review', 'rating', 'collection'] as $candidate) {
            $sources[$candidate] = $this->createSource($actor, $candidate);
        }
        $entry = SocialActivity::query()->sole();
        $this->assertSame($kind, $entry->kind);
        $this->assertSame($sources[$kind]->id, $entry->source_id);
        $this->assertNotSame(550, $entry->source_id);
        $this->assertSame($actor->id, $entry->user_id);
        $this->assertNotNull($entry->occurred_at);
        $this->assertEqualsCanonicalizing(['id', 'user_id', 'kind', 'source_id', 'occurred_at'], array_keys($entry->getAttributes()));
    }

    public function test_review_edits_and_moderation_preserve_position_and_never_publish_history(): void
    {
        $actor = User::factory()->create();
        $moderator = User::factory()->create(['role' => 'moderator']);
        $historical = $this->createSource($actor, 'review');
        $this->sharing($actor);
        app(ReviewService::class)->update($actor, 550, $historical->id, ['body' => 'Historical edit']);
        $this->assertDatabaseCount('social_activities', 0);
        $review = $this->createSource($actor, 'review', 551);
        $before = $this->entry('review', $review->id)->getAttributes();
        $this->travel(5)->seconds();
        app(ReviewService::class)->update($actor, 551, $review->id, ['body' => 'Current edit', 'contains_spoilers' => false]);
        $this->assertSame($before, $this->entry('review', $review->id)->getAttributes());
        app(ModerationService::class)->changeReview($moderator, $review->id, 'visibility', 'hidden', 'Fixture');
        $this->assertSame($before, $this->entry('review', $review->id)->getAttributes());
        app(ModerationService::class)->changeReview($moderator, $review->id, 'moderator_spoiler', true, 'Fixture');
        app(ModerationService::class)->changeReview($moderator, $review->id, 'visibility', 'visible', 'Fixture');
        $this->assertSame($before, $this->entry('review', $review->id)->getAttributes());
        $this->assertFalse($review->fresh()->contains_spoilers);
        $this->assertTrue($review->fresh()->moderator_spoiler);
        $this->assertDatabaseCount('administrative_actions', 3);
        app(ModerationService::class)->changeReview($moderator, $review->id, 'visibility', 'hidden', 'Fixture');
        app(ActivityPrivacyService::class)->update($actor, ['share_reviews' => false]);
        app(ModerationService::class)->changeReview($moderator, $review->id, 'visibility', 'visible', 'Fixture');
        $this->assertDatabaseCount('social_activities', 0);
    }

    public function test_rating_changes_replace_activity_but_repeats_preserve_position_and_source_timestamps(): void
    {
        $actor = User::factory()->create();
        $rating = $this->createSource($actor, 'rating');
        $created = $rating->created_at->toISOString();
        $this->sharing($actor);
        app(RatingService::class)->put($actor, 550, 3);
        $this->assertDatabaseCount('social_activities', 0);
        $this->travel(5)->seconds();
        app(RatingService::class)->put($actor, 550, 4);
        $first = $this->entry('rating', $rating->id);
        $this->travel(5)->seconds();
        app(RatingService::class)->put($actor, 550, 4);
        $this->assertSame($first->getAttributes(), $this->entry('rating', $rating->id)->getAttributes());
        $this->assertSame($created, $rating->fresh()->created_at->toISOString());
        $this->assertTrue($rating->fresh()->updated_at->greaterThan($first->occurred_at));
        $this->travel(5)->seconds();
        app(RatingService::class)->put($actor, 550, 5);
        $replacement = $this->entry('rating', $rating->id);
        $this->assertGreaterThan($first->id, $replacement->id);
        $this->assertTrue($replacement->occurred_at->greaterThan($first->occurred_at));
        $this->assertDatabaseCount('social_activities', 1);
        $this->assertSame(5, $rating->fresh()->rating);
        $this->assertSame(5.0, app(RatingService::class)->statistics(550)['average_rating']);
    }

    public function test_collection_publication_withdrawal_republication_and_nonqualifying_changes(): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $service = app(CollectionService::class);
        $collection = $service->create($actor, ['name' => 'Private fixture']);
        $this->assertDatabaseCount('social_activities', 0);
        $service->update($actor, $collection->id, ['visibility' => 'public']);
        $first = $this->entry('collection', $collection->id);
        $this->travel(5)->seconds();
        $service->update($actor, $collection->id, ['visibility' => 'public', 'name' => 'Edited', 'description' => 'Updated']);
        $service->add($actor, $collection->id, 550);
        $service->remove($actor, $collection->id, 550);
        $this->assertSame($first->getAttributes(), $this->entry('collection', $collection->id)->getAttributes());
        $service->update($actor, $collection->id, ['visibility' => 'private']);
        $this->assertDatabaseCount('social_activities', 0);
        $service->update($actor, $collection->id, ['visibility' => 'public']);
        $second = $this->entry('collection', $collection->id);
        $this->assertGreaterThan($first->id, $second->id);
        $this->assertTrue($second->occurred_at->greaterThan($first->occurred_at));
        $service->delete($actor, $collection->id);
        $this->assertDatabaseCount('social_activities', 0);
        $this->assertDatabaseMissing('collections', ['id' => $collection->id]);
    }

    public function test_historical_public_collection_edits_do_not_publish_after_enabling(): void
    {
        $actor = User::factory()->create();
        $collection = $this->createSource($actor, 'collection');
        $this->sharing($actor);
        $service = app(CollectionService::class);
        $service->update($actor, $collection->id, ['name' => 'Edit', 'visibility' => 'public']);
        $service->add($actor, $collection->id, 550);
        $this->assertDatabaseCount('social_activities', 0);
        $service->update($actor, $collection->id, ['visibility' => 'private']);
        $service->update($actor, $collection->id, ['visibility' => 'public']);
        $this->assertDatabaseCount('social_activities', 1);
    }

    public function test_all_system_collections_are_excluded_even_with_inconsistent_public_visibility(): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $favorites = $actor->collections()->where('system_key', 'favorites')->sole();
        $favorites->update(['visibility' => 'public']);
        $other = $actor->collections()->create(['name' => 'System fixture', 'system_key' => 'future-system', 'visibility' => 'public']);
        foreach ([$favorites, $other] as $source) {
            DB::transaction(fn () => app(ActivityService::class)->record($actor, $source));
        }
        $this->assertDatabaseCount('social_activities', 0);
    }

    #[DataProvider('kinds')]
    public function test_disable_reenable_never_restores_prior_source_activity(string $kind): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $old = $this->createSource($actor, $kind);
        $first = SocialActivity::query()->sole();
        app(ActivityPrivacyService::class)->update($actor, [SocialActivity::PRIVACY_SETTINGS[$kind] => false]);
        $this->assertDatabaseCount('social_activities', 0);
        app(ActivityPrivacyService::class)->update($actor, [SocialActivity::PRIVACY_SETTINGS[$kind] => true]);
        match ($kind) {
            'review' => app(ReviewService::class)->update($actor, 550, $old->id, ['body' => 'Edited old review']),
            'rating' => app(RatingService::class)->put($actor, 550, 3),
            'collection' => app(CollectionService::class)->update($actor, $old->id, ['name' => 'Edited old collection', 'visibility' => 'public']),
        };
        $this->assertDatabaseCount('social_activities', 0);
        $new = $this->createSource($actor, $kind, 551);
        $entry = SocialActivity::query()->sole();
        $this->assertSame($new->id, $entry->source_id);
        $this->assertNotSame($old->id, $entry->source_id);
        $this->assertGreaterThan($first->id, $entry->id);
    }

    public static function ineligibleActors(): array
    {
        $cases = [];
        foreach (['user', 'moderator', 'admin'] as $role) {
            foreach (['restricted', 'banned', 'deactivated', 'unverified', 'pending'] as $state) {
                $cases[] = [$role, $state];
            }
        }

        return $cases;
    }

    #[DataProvider('ineligibleActors')]
    public function test_recording_rechecks_stale_actor_and_has_no_role_bypass(string $role, string $state): void
    {
        $actor = User::factory()->create(['role' => $role]);
        $sources = [];
        foreach (['review', 'rating', 'collection'] as $kind) {
            $sources[] = $this->createSource($actor, $kind);
        }
        $this->sharing($actor);
        DB::table('users')->where('id', $actor->id)->update(match ($state) {
            'unverified' => ['email_verified_at' => null], 'pending' => ['invitation_pending' => true],
            default => ['account_status' => $state],
        });
        foreach ($sources as $source) {
            DB::transaction(fn () => app(ActivityService::class)->record($actor, $source));
        }
        $this->assertDatabaseCount('social_activities', 0);
    }

    public function test_fresh_source_visibility_and_ownership_are_authoritative(): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $review = $actor->reviews()->create(['tmdb_id' => 550, 'body' => 'Fixture']);
        DB::table('reviews')->where('id', $review->id)->update(['visibility' => 'hidden']);
        DB::transaction(fn () => app(ActivityService::class)->record($actor, $review));
        $collection = $actor->collections()->create(['name' => 'Fixture', 'visibility' => 'public']);
        DB::table('collections')->where('id', $collection->id)->update(['visibility' => 'private']);
        DB::transaction(fn () => app(ActivityService::class)->record($actor, $collection));
        $this->assertDatabaseCount('social_activities', 0);
        $other = User::factory()->create();
        $review->user_id = $other->id;
        $this->expectException(LogicException::class);
        DB::transaction(fn () => app(ActivityService::class)->record($other, $review));
    }

    public function test_restricted_private_operations_and_authorized_withdrawals_remain_available(): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $review = $this->createSource($actor, 'review');
        $collection = $this->createSource($actor, 'collection');
        $actor->forceFill(['account_status' => 'restricted'])->save();
        app(ReviewService::class)->delete($actor, 550, $review->id);
        app(CollectionService::class)->update($actor, $collection->id, ['visibility' => 'private']);
        $private = app(CollectionService::class)->create($actor, ['name' => 'Still private']);
        app(CollectionService::class)->add($actor, $private->id, 551);
        app(CollectionService::class)->remove($actor, $private->id, 551);
        app(CollectionService::class)->delete($actor, $private->id);
        $this->assertDatabaseCount('social_activities', 0);
        $this->assertDatabaseHas('collections', ['id' => $collection->id, 'visibility' => 'private']);
    }

    public function test_source_deletion_is_actor_and_kind_scoped_and_retains_report_audit_and_aggregates(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $this->sharing($a);
        $this->sharing($b);
        $review = $this->createSource($a, 'review');
        $rating = $this->createSource($a, 'rating');
        $other = $this->createSource($b, 'review');
        DB::table('reports')->insert(['reporter_id' => $b->id, 'target_type' => 'review', 'target_id' => $review->id, 'reason' => 'other']);
        DB::table('administrative_actions')->insert(['actor_id' => $b->id, 'action' => 'review.hidden', 'target_type' => 'review', 'target_id' => $review->id, 'created_at' => now()]);
        app(ReviewService::class)->delete($a, 550, $review->id);
        $this->assertDatabaseMissing('social_activities', ['kind' => 'review', 'source_id' => $review->id]);
        $this->assertDatabaseHas('social_activities', ['kind' => 'review', 'source_id' => $other->id]);
        $this->assertDatabaseHas('social_activities', ['kind' => 'rating', 'source_id' => $rating->id]);
        app(RatingService::class)->remove($a, 550);
        app(RatingService::class)->remove($a, 550);
        $this->assertDatabaseCount('social_activities', 1);
        $this->assertSame(0, app(RatingService::class)->statistics(550)['total_ratings']);
        $this->assertDatabaseCount('reports', 1);
        $this->assertDatabaseCount('administrative_actions', 1);
    }

    #[DataProvider('kinds')]
    public function test_cleanup_does_not_depend_on_current_consent(string $kind): void
    {
        $actor = User::factory()->create();
        $source = $this->createSource($actor, $kind);
        // Inconsistent residual index fixture while preferences are missing/disabled.
        DB::table('social_activities')->insert(['user_id' => $actor->id, 'kind' => $kind, 'source_id' => $source->id]);
        match ($kind) {
            'review' => app(ReviewService::class)->delete($actor, 550, $source->id),
            'rating' => app(RatingService::class)->remove($actor, 550),
            'collection' => app(CollectionService::class)->delete($actor, $source->id),
        };
        $this->assertDatabaseCount('social_activities', 0);
        $this->assertDatabaseCount('user_activity_settings', 0);
    }

    public static function writeFailures(): array
    {
        return [['review', 'source'], ['rating', 'source'], ['collection', 'source'],
            ['review', 'activity'], ['rating', 'activity'], ['collection', 'activity']];
    }

    private function failAfter(string $verb, string $table): \Closure
    {
        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $verb, $table): void {
            if ($armed && str_starts_with(strtolower($query->sql), $verb) && str_contains($query->sql, $table)) {
                $armed = false;
                throw new \RuntimeException('Synthetic write failure');
            }
        });

        return function () use (&$armed): void {
            $this->assertFalse($armed, 'Failure injection must reach the actual SQL write.');
        };
    }

    #[DataProvider('writeFailures')]
    public function test_failed_source_or_activity_insert_rolls_back_the_entire_operation(string $kind, string $point): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $table = match ($kind) {
            'review' => 'reviews', 'rating' => 'movie_ratings', 'collection' => 'collections',
        };
        $before = DB::table($table)->orderBy('id')->get()->toJson();
        $assertInjected = $this->failAfter('insert', $point === 'activity' ? 'social_activities' : $table);
        try {
            $this->createSource($actor, $kind);
            $this->fail('The synthetic failure must propagate.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic write failure', $e->getMessage());
        }
        $assertInjected();
        $this->assertSame($before, DB::table($table)->orderBy('id')->get()->toJson());
        $this->assertDatabaseCount('social_activities', 0);
    }

    public static function replacementFailures(): array
    {
        return [['delete'], ['insert']];
    }

    #[DataProvider('replacementFailures')]
    public function test_failed_rating_replacement_restores_old_rating_and_activity(string $verb): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $rating = $this->createSource($actor, 'rating');
        $before = $this->entry('rating', $rating->id)->getAttributes();
        $assertInjected = $this->failAfter($verb, 'social_activities');
        try {
            app(RatingService::class)->put($actor, 550, 5);
            $this->fail('Replacement must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic write failure', $e->getMessage());
        }
        $assertInjected();
        $this->assertSame(3, $rating->fresh()->rating);
        $this->assertSame($before, $this->entry('rating', $rating->id)->getAttributes());
    }

    public static function cleanupFailures(): array
    {
        return [['review', 'activity'], ['review', 'source'], ['rating', 'activity'], ['rating', 'source'],
            ['collection', 'activity'], ['collection', 'source'], ['withdraw', 'activity'], ['withdraw', 'source']];
    }

    #[DataProvider('cleanupFailures')]
    public function test_cleanup_and_source_deletion_or_withdrawal_are_atomic(string $kind, string $point): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $source = $this->createSource($actor, $kind === 'withdraw' ? 'collection' : $kind);
        $before = SocialActivity::query()->sole()->getAttributes();
        $table = $point === 'activity' ? 'social_activities' : $source->getTable();
        $assertInjected = $this->failAfter($kind === 'withdraw' && $point === 'source' ? 'update' : 'delete', $table);
        try {
            match ($kind) {
                'review' => app(ReviewService::class)->delete($actor, 550, $source->id),
                'rating' => app(RatingService::class)->remove($actor, 550),
                'collection' => app(CollectionService::class)->delete($actor, $source->id),
                'withdraw' => app(CollectionService::class)->update($actor, $source->id, ['visibility' => 'private']),
            };
            $this->fail('Cleanup must fail.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Synthetic write failure', $e->getMessage());
        }
        $assertInjected();
        $this->assertNotNull($source->fresh());
        if ($source instanceof Collection) {
            $this->assertSame('public', $source->fresh()->visibility);
        }
        $this->assertSame($before, SocialActivity::query()->sole()->getAttributes());
    }

    public function test_record_is_idempotent_and_rejects_missing_or_foreign_sources(): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $source = $this->createSource($actor, 'review');
        $before = SocialActivity::query()->sole()->getAttributes();
        DB::transaction(fn () => app(ActivityService::class)->record($actor, $source));
        $this->assertSame($before, SocialActivity::query()->sole()->getAttributes());
        $source->delete();
        $this->expectException(LogicException::class);
        DB::transaction(fn () => app(ActivityService::class)->record($actor, $source));
    }

    public static function movieSources(): array
    {
        return [['review'], ['rating']];
    }

    #[DataProvider('movieSources')]
    public function test_consent_revoked_during_preflight_is_observed_inside_the_source_transaction(string $kind): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $level = DB::transactionLevel();
        $metadata = \Mockery::mock(LibraryMetadata::class);
        $metadata->shouldReceive('confirm')->once()->andReturnUsing(function () use ($actor, $kind, $level): void {
            $this->assertSame($level, DB::transactionLevel());
            app(ActivityPrivacyService::class)->update($actor, [SocialActivity::PRIVACY_SETTINGS[$kind] => false]);
        });
        $this->app->instance(LibraryMetadata::class, $metadata);
        $source = $this->createSource($actor, $kind);
        $this->assertNotNull($source->fresh());
        $this->assertDatabaseCount('social_activities', 0);
    }

    #[DataProvider('movieSources')]
    public function test_account_change_during_preflight_prevents_the_source_write(string $kind): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $metadata = \Mockery::mock(LibraryMetadata::class);
        $metadata->shouldReceive('confirm')->once()->andReturnUsing(function () use ($actor): void {
            DB::table('users')->where('id', $actor->id)->update(['account_status' => 'restricted']);
        });
        $this->app->instance(LibraryMetadata::class, $metadata);
        try {
            $this->createSource($actor, $kind);
            $this->fail('Fresh account restriction must be enforced.');
        } catch (HttpResponseException $e) {
            $this->assertSame('ACCOUNT_RESTRICTED', json_decode($e->getResponse()->getContent(), true)['code']);
        }
        $this->assertDatabaseCount($kind === 'review' ? 'reviews' : 'movie_ratings', 0);
        $this->assertDatabaseCount('social_activities', 0);
    }

    public function test_cleanup_rejects_a_foreign_source_without_deleting_its_activity(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $this->sharing($owner);
        $review = $this->createSource($owner, 'review');
        try {
            DB::transaction(fn () => app(ActivityService::class)->remove($other, $review));
            $this->fail('A foreign source must be rejected.');
        } catch (LogicException) {
            $this->assertDatabaseHas('social_activities', ['user_id' => $owner->id, 'source_id' => $review->id, 'kind' => 'review']);
        }
    }

    public function test_inconsistent_index_ownership_is_not_silently_reused(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $review = $this->createSource($owner, 'review');
        $this->sharing($owner);
        DB::table('social_activities')->insert(['user_id' => $other->id, 'kind' => 'review', 'source_id' => $review->id]);
        $this->expectException(LogicException::class);
        DB::transaction(fn () => app(ActivityService::class)->record($owner, $review));
    }

    public function test_meaningful_rating_change_with_disabled_sharing_removes_an_inconsistent_old_entry(): void
    {
        $actor = User::factory()->create();
        $this->sharing($actor);
        $rating = $this->createSource($actor, 'rating');
        DB::table('user_activity_settings')->where('user_id', $actor->id)->update(['share_ratings' => false]);
        app(RatingService::class)->put($actor, 550, 5);
        $this->assertSame(5, $rating->fresh()->rating);
        $this->assertDatabaseCount('social_activities', 0);
    }
}

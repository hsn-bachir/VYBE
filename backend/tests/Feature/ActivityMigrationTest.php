<?php

namespace Tests\Feature;

use App\Models\ActivityPrivacySetting;
use App\Models\SocialActivity;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MigrationTestCase;

class ActivityMigrationTest extends MigrationTestCase
{
    public function test_upgrade_rollback_and_reapplication_preserve_existing_data_without_backfill(): void
    {
        $migration = require database_path('migrations/2026_11_27_000001_create_activity_sharing_tables.php');
        $migration->down();
        $user = User::factory()->create();
        $collection = $user->collections()->create(['name' => 'Preserved', 'visibility' => 'private']);
        $collection->movies()->create(['tmdb_id' => 550]);
        DB::table('reviews')->insert(['user_id' => $user->id, 'tmdb_id' => 550, 'body' => 'Preserved']);
        DB::table('movie_ratings')->insert(['user_id' => $user->id, 'tmdb_id' => 550, 'rating' => 5]);
        $tables = ['users', 'collections', 'collection_movies', 'reviews', 'movie_ratings'];
        $before = [];
        foreach ($tables as $table) {
            $before[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        for ($i = 0; $i < 2; $i++) {
            $migration->up();
            $this->assertDatabaseCount('user_activity_settings', 0);
            $this->assertDatabaseCount('social_activities', 0);
            foreach ($tables as $table) {
                $this->assertSame($before[$table], DB::table($table)->orderBy('id')->get()->toJson());
            }
            $migration->down();
            $this->assertFalse(Schema::hasTable('social_activities'));
            $this->assertFalse(Schema::hasTable('user_activity_settings'));
        }
        $migration->up();
        $indexes = collect(Schema::getIndexes('social_activities'))->keyBy('name');
        $this->assertSame(['kind', 'source_id'], $indexes['social_activities_kind_source_id_unique']['columns']);
        $this->assertTrue($indexes['social_activities_kind_source_id_unique']['unique']);
        $this->assertSame(['user_id', 'id'], $indexes['social_activities_user_id_id_index']['columns']);
        $primary = collect(Schema::getIndexes('user_activity_settings'))->firstWhere('primary', true);
        $this->assertSame(['user_id'], $primary['columns']);
        foreach (['user_activity_settings', 'social_activities'] as $table) {
            $this->assertCount(1, Schema::getForeignKeys($table));
            $this->assertSame('cascade', strtolower(Schema::getForeignKeys($table)[0]['on_delete']));
        }
        $this->assertEqualsCanonicalizing(['id', 'user_id', 'kind', 'source_id', 'occurred_at'], Schema::getColumnListing('social_activities'));
        $this->assertEqualsCanonicalizing(['user_id', 'share_reviews', 'share_ratings', 'share_collections', 'created_at', 'updated_at'], Schema::getColumnListing('user_activity_settings'));
        foreach (['user_activity_settings' => ['user_id', 'share_reviews', 'share_ratings', 'share_collections'],
            'social_activities' => ['id', 'user_id', 'kind', 'source_id', 'occurred_at']] as $table => $required) {
            $columns = collect(Schema::getColumns($table))->keyBy('name');
            foreach ($required as $name) {
                $this->assertFalse($columns[$name]['nullable'], $table.'.'.$name.' must be non-null');
            }
        }
        DB::table('user_activity_settings')->insert(['user_id' => $user->id]);
        $this->assertSame(['share_reviews' => false, 'share_ratings' => false, 'share_collections' => false], ActivityPrivacySetting::query()->sole()->only(['share_reviews', 'share_ratings', 'share_collections']));
        DB::table('social_activities')->insert(['user_id' => $user->id, 'kind' => 'review', 'source_id' => 1]);
        $this->assertNotNull(SocialActivity::query()->sole()->occurred_at);
    }

    public static function invalidRows(): array
    {
        return [['settings_duplicate'], ['settings_foreign'], ['activity_foreign'], ['source_duplicate'],
            ['kind_invalid'], ['kind_invalid_update'], ['kind_null'], ['source_null'], ['occurred_null'],
            ['settings_reviews_null'], ['settings_ratings_null'], ['settings_collections_null']];
    }

    #[DataProvider('invalidRows')]
    public function test_database_enforces_constraints(string $case): void
    {
        $user = User::factory()->create();
        $settings = ['user_id' => $user->id];
        $activity = ['user_id' => $user->id, 'kind' => 'review', 'source_id' => 1];
        if ($case === 'settings_duplicate') {
            DB::table('user_activity_settings')->insert($settings);
        } elseif ($case === 'settings_foreign') {
            $settings['user_id'] = 2147483647;
        } elseif (str_starts_with($case, 'settings_')) {
            $settings['share_'.str_replace(['settings_', '_null'], '', $case)] = null;
        } elseif ($case === 'activity_foreign') {
            $activity['user_id'] = 2147483647;
        } elseif ($case === 'source_duplicate') {
            DB::table('social_activities')->insert($activity);
            $activity['user_id'] = User::factory()->create()->id;
        } elseif ($case === 'kind_invalid_update') {
            $id = DB::table('social_activities')->insertGetId($activity);
            $this->expectException(QueryException::class);
            DB::table('social_activities')->where('id', $id)->update(['kind' => 'unknown']);

            return;
        } else {
            $activity[match ($case) {
                'kind_invalid', 'kind_null' => 'kind', 'source_null' => 'source_id', default => 'occurred_at',
            }] = $case === 'kind_invalid' ? 'unknown' : null;
        }
        $this->expectException(QueryException::class);
        DB::table(str_starts_with($case, 'settings_') ? 'user_activity_settings' : 'social_activities')
            ->insert(str_starts_with($case, 'settings_') ? $settings : $activity);
    }

    public function test_cross_kind_sources_are_distinct_and_actual_user_deletion_cascades_only_their_rows(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        foreach ([$a, $b] as $user) {
            DB::table('user_activity_settings')->insert(['user_id' => $user->id]);
        }
        foreach (['review', 'rating', 'collection'] as $kind) {
            DB::table('social_activities')->insert(['user_id' => $a->id, 'kind' => $kind, 'source_id' => 1]);
        }
        DB::table('social_activities')->insert(['user_id' => $b->id, 'kind' => 'review', 'source_id' => 2]);
        $a->delete();
        $this->assertDatabaseCount('social_activities', 1);
        $this->assertDatabaseCount('user_activity_settings', 1);
        $this->assertDatabaseHas('social_activities', ['user_id' => $b->id]);
        $this->assertDatabaseHas('user_activity_settings', ['user_id' => $b->id]);
        $this->assertDatabaseHas('users', ['id' => $b->id]);
    }
}

<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MigrationTestCase;

class SocialNotificationMigrationTest extends MigrationTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (require database_path('migrations/2026_12_02_000001_add_movie_night_sources_to_social_notifications.php'))->down();
        // These unchanged assertions exercise the original six-column migration.
        (require database_path('migrations/2026_11_29_000001_add_report_source_to_social_notifications.php'))->down();
    }

    public function test_upgrade_indexes_rollback_and_no_backfill_preserve_existing_records(): void
    {
        $migration = require database_path('migrations/2026_11_28_000001_create_social_notifications_table.php');
        $migration->down();
        $a = User::factory()->create();
        $b = User::factory()->create();
        DB::table('user_follows')->insert(['follower_id' => $a->id, 'followed_id' => $b->id]);
        $migration->up();
        $this->assertDatabaseCount('social_notifications', 0);
        $this->assertEqualsCanonicalizing(['id', 'recipient_id', 'actor_id', 'kind', 'created_at', 'read_at'], Schema::getColumnListing('social_notifications'));
        $indexes = collect(Schema::getIndexes('social_notifications'))->keyBy('name');
        $this->assertSame(['actor_id', 'recipient_id', 'kind'], $indexes['social_notifications_pair_kind_unique']['columns']);
        $this->assertTrue($indexes['social_notifications_pair_kind_unique']['unique']);
        $this->assertSame(['recipient_id', 'id'], $indexes['social_notifications_history']['columns']);
        $this->assertSame(['recipient_id', 'read_at', 'id'], $indexes['social_notifications_unread']['columns']);
        $this->assertCount(2, Schema::getForeignKeys('social_notifications'));
        $id = DB::table('social_notifications')->insertGetId(['actor_id' => $a->id, 'recipient_id' => $b->id, 'kind' => 'follow']);
        $this->assertNull(DB::table('social_notifications')->where('id', $id)->value('read_at'));
        $this->assertNotNull(DB::table('social_notifications')->where('id', $id)->value('created_at'));
        $migration->down();
        $this->assertDatabaseHas('users', ['id' => $a->id]);
        $this->assertDatabaseHas('user_follows', ['follower_id' => $a->id, 'followed_id' => $b->id]);
        $migration->up();
        $this->assertDatabaseCount('social_notifications', 0);
    }

    public static function invalidRows(): array
    {
        return [['duplicate'], ['actor'], ['recipient'], ['null_actor'], ['null_recipient']];
    }

    #[DataProvider('invalidRows')]
    public function test_constraints(string $case): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $row = ['actor_id' => $a->id, 'recipient_id' => $b->id, 'kind' => 'follow'];
        if ($case === 'duplicate') {
            DB::table('social_notifications')->insert($row);
        } else {
            $row[str_contains($case, 'actor') ? 'actor_id' : 'recipient_id'] = str_starts_with($case, 'null_') ? null : 2147483647;
        }
        $this->expectException(QueryException::class);
        DB::table('social_notifications')->insert($row);
    }

    public function test_physical_deletion_cascades_both_roles_only(): void
    {
        [$a, $b, $c] = User::factory()->count(3)->create()->all();
        DB::table('social_notifications')->insert([
            ['actor_id' => $a->id, 'recipient_id' => $b->id, 'kind' => 'follow'],
            ['actor_id' => $b->id, 'recipient_id' => $a->id, 'kind' => 'follow'],
            ['actor_id' => $b->id, 'recipient_id' => $c->id, 'kind' => 'follow'],
        ]);
        $a->delete();
        $this->assertDatabaseCount('social_notifications', 1);
        $this->assertDatabaseHas('social_notifications', ['actor_id' => $b->id, 'recipient_id' => $c->id]);
    }
}

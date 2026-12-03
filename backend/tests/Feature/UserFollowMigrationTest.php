<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\MigrationTestCase;

class UserFollowMigrationTest extends MigrationTestCase
{
    public function test_upgrade_rollback_preserve_existing_data_and_indexes_match_access_paths(): void
    {
        $migration = require database_path('migrations/2026_11_26_000001_create_user_follows_table.php');
        $migration->down();
        $user = User::factory()->create();
        $collection = $user->collections()->create(['name' => 'Preserved', 'visibility' => 'private']);
        $collection->movies()->create(['tmdb_id' => 550]);
        $migration->up();
        $this->assertDatabaseCount('user_follows', 0);
        $this->assertEqualsCanonicalizing(['id', 'follower_id', 'followed_id', 'created_at'], Schema::getColumnListing('user_follows'));
        $indexes = collect(Schema::getIndexes('user_follows'))->keyBy('name');
        $this->assertSame(['follower_id', 'followed_id'], $indexes['user_follows_pair_unique']['columns']);
        $this->assertTrue($indexes['user_follows_pair_unique']['unique']);
        $this->assertSame(['follower_id', 'created_at', 'id'], $indexes['user_follows_following_order']['columns']);
        $this->assertSame(['followed_id', 'created_at', 'id'], $indexes['user_follows_followers_order']['columns']);
        $this->assertCount(2, Schema::getForeignKeys('user_follows'));
        $migration->down();
        $this->assertFalse(Schema::hasTable('user_follows'));
        $this->assertDatabaseHas('users', ['id' => $user->id]);
        $this->assertDatabaseHas('collections', ['id' => $collection->id, 'visibility' => 'private']);
        $this->assertDatabaseHas('collection_movies', ['collection_id' => $collection->id, 'tmdb_id' => 550]);
        $migration->up();
    }

    public static function invalidRows(): array
    {
        return [['duplicate'], ['self'], ['self_update'], ['missing_follower'], ['missing_followed']];
    }

    #[DataProvider('invalidRows')]
    public function test_database_constraints_are_authoritative(string $case): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $row = ['follower_id' => $a->id, 'followed_id' => $b->id];
        if ($case === 'self_update') {
            DB::table('user_follows')->insert($row);
            $this->expectException(QueryException::class);
            DB::table('user_follows')->where($row)->update(['followed_id' => $a->id]);

            return;
        }
        if ($case === 'duplicate') {
            DB::table('user_follows')->insert($row);
        } elseif ($case === 'self') {
            $row['followed_id'] = $a->id;
        } elseif ($case === 'missing_follower') {
            $row['follower_id'] = 2147483647;
        } else {
            $row['followed_id'] = 2147483647;
        }
        $this->expectException(QueryException::class);
        DB::table('user_follows')->insert($row);
    }

    public function test_actual_user_deletion_cascades_both_directions_only(): void
    {
        $a = User::factory()->create();
        $b = User::factory()->create();
        $c = User::factory()->create();
        DB::table('user_follows')->insert([
            ['follower_id' => $a->id, 'followed_id' => $b->id],
            ['follower_id' => $b->id, 'followed_id' => $a->id],
            ['follower_id' => $b->id, 'followed_id' => $c->id],
        ]);
        $this->assertNotNull(DB::table('user_follows')->value('created_at'));
        $a->delete();
        $this->assertDatabaseCount('user_follows', 1);
        $this->assertDatabaseHas('user_follows', ['follower_id' => $b->id, 'followed_id' => $c->id]);
        $this->assertDatabaseHas('users', ['id' => $b->id]);
    }
}

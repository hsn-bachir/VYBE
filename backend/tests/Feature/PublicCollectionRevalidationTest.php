<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class PublicCollectionRevalidationTest extends TestCase
{
    use RefreshDatabase;

    private function catalog(callable $during): void
    {
        config(['movie_catalog.url' => 'http://catalog.test', 'movie_catalog.token' => 'test-only']);
        Http::preventStrayRequests();
        $level = DB::transactionLevel();
        Http::fake(function ($request) use ($during, $level) {
            $this->assertSame($level, DB::transactionLevel());
            $during();
            $ids = $request['tmdb_ids'];

            return Http::response(['data' => array_map(fn ($id) => ['tmdb_id' => $id, 'title' => 'Old movie '.$id,
                'poster_path' => null, 'backdrop_path' => null, 'overview' => null, 'release_date' => null,
                'tmdb_rating' => null, 'tmdb_vote_count' => null], $ids),
                'meta' => ['requested_count' => count($ids), 'returned_count' => count($ids), 'missing_tmdb_ids' => []]]);
        });
    }

    private function url(string $surface, User $owner, Collection $collection): string
    {
        return match ($surface) {
            'discovery' => '/api/v1/collections',
            'author' => '/api/v1/users/'.$owner->id.'/collections',
            'movies' => '/api/v1/collections/'.$collection->id.'/movies',
        };
    }

    public static function revocations(): array
    {
        $cases = [];
        foreach (['discovery', 'author', 'movies'] as $surface) {
            foreach (['private', 'system', 'deleted', 'banned', 'unverified', 'pending'] as $change) {
                $cases[$surface.' '.$change] = [$surface, $change];
            }
        }

        return $cases;
    }

    #[DataProvider('revocations')]
    public function test_public_reads_revalidate_after_catalog(string $surface, string $change): void
    {
        $owner = User::factory()->create();
        $collection = $owner->collections()->create(['name' => 'Public fixture', 'visibility' => 'public']);
        $collection->movies()->create(['tmdb_id' => 550]);
        $this->catalog(function () use ($change, $collection, $owner) {
            match ($change) {
                'private' => $collection->update(['visibility' => 'private']),
                'system' => $collection->forceFill(['system_key' => 'fixture-system'])->save(),
                'deleted' => $collection->delete(),
                'banned' => $owner->forceFill(['account_status' => 'banned'])->save(),
                'unverified' => $owner->forceFill(['email_verified_at' => null])->save(),
                'pending' => $owner->forceFill(['invitation_pending' => true])->save(),
            };
        });
        $response = $this->get($this->url($surface, $owner, $collection))->assertHeader('Cache-Control', 'no-store, private');
        if ($surface === 'movies' || $surface === 'author' && in_array($change, ['banned', 'unverified', 'pending'])) {
            $response->assertNotFound()->assertExactJson(['message' => 'Not found.']);
        } else {
            $response->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 0);
        }
        Http::assertSentCount(1);
    }

    public static function listings(): array
    {
        return [['discovery'], ['author']];
    }

    #[DataProvider('listings')]
    public function test_current_collection_identity_metadata_and_previews_are_projected(string $surface): void
    {
        $owner = User::factory()->create();
        $collection = $owner->collections()->create(['name' => 'Old name', 'visibility' => 'public']);
        $collection->movies()->create(['tmdb_id' => 550]);
        $this->catalog(function () use ($collection, $owner) {
            $owner->update(['username' => 'currentcreator']);
            $collection->update(['name' => 'Current name', 'description' => 'Current description']);
            $collection->movies()->delete();
            $collection->movies()->create(['tmdb_id' => 551]);
        });
        $this->get($this->url($surface, $owner, $collection))->assertOk()->assertJsonPath('data.0.name', 'Current name')
            ->assertJsonPath('data.0.description', 'Current description')->assertJsonPath('data.0.creator.username', 'currentcreator')
            ->assertJsonPath('data.0.movie_count', 1)->assertJsonPath('data.0.preview_movies', [['tmdb_id' => 551, 'title' => null, 'poster_path' => null]]);
        Http::assertSentCount(1);
    }

    public function test_removed_movie_candidates_are_not_refilled_or_returned_from_old_relations(): void
    {
        $owner = User::factory()->create();
        $collection = $owner->collections()->create(['name' => 'Fixture', 'visibility' => 'public']);
        $collection->movies()->create(['tmdb_id' => 550]);
        $this->catalog(function () use ($collection) {
            $collection->movies()->delete();
            $collection->movies()->create(['tmdb_id' => 551]);
        });
        $this->get($this->url('movies', $owner, $collection))->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total_results', 1);
        Http::assertSentCount(1);
    }
}

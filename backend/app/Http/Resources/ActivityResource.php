<?php

namespace App\Http\Resources;

use App\Models\Collection;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class ActivityResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $row = $this->resource['row'];
        $actor = (new User)->setRawAttributes(['id' => $row->actor_id, 'username' => $row->username, 'avatar_url' => $row->avatar_url]);
        $common = ['id' => (string) $row->id, 'kind' => $row->kind,
            'occurred_at' => Carbon::parse($row->occurred_at, 'UTC')->utc()->toISOString(),
            'actor' => new PublicProfileResource($actor)];
        if ($row->kind === 'collection') {
            $previews = $this->resource['previews']->map(function ($preview): array {
                $movie = $this->resource['metadata'][(int) $preview->tmdb_id]['movie'] ?? null;

                return ['tmdb_id' => (int) $preview->tmdb_id, 'title' => $movie['title'] ?? null, 'poster_path' => $movie['poster_path'] ?? null];
            })->all();
            $collection = (new Collection)->setRawAttributes(['id' => $row->collection_id, 'name' => $row->name,
                'description' => $row->description, 'movies_count' => $row->movie_count, 'preview_movies' => $previews]);
            $collection->setRelation('user', $actor);

            return $common + ['collection' => new PublicCollectionResource($collection)];
        }
        $movieId = (int) ($row->kind === 'review' ? $row->review_movie : $row->rating_movie);
        $source = $row->kind === 'review' ? ['review' => ['id' => (string) $row->review_id, 'tmdb_id' => $movieId, 'body' => $row->body,
            'contains_spoilers' => (bool) ($row->contains_spoilers || $row->moderator_spoiler),
            'created_at' => $row->review_created_at === null ? null : Carbon::parse($row->review_created_at, 'UTC')->utc()->toISOString(),
            'updated_at' => $row->review_updated_at === null ? null : Carbon::parse($row->review_updated_at, 'UTC')->utc()->toISOString()]]
            : ['rating' => ['tmdb_id' => $movieId, 'rating' => (int) $row->rating]];
        $metadata = $this->resource['metadata'][$movieId] ?? ['movie' => null, 'status' => 'missing'];

        return $common + $source + ['movie' => $metadata['movie'], 'metadata_status' => $metadata['status']];
    }
}

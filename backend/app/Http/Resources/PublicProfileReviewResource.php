<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class PublicProfileReviewResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => (string) $this->resource->getRawOriginal('id'), 'tmdb_id' => $this->tmdb_id,
            'author' => new PublicProfileResource($this->user), 'body' => $this->body,
            'contains_spoilers' => (bool) ($this->contains_spoilers || $this->moderator_spoiler),
            'created_at' => $this->created_at?->toISOString(), 'updated_at' => $this->updated_at?->toISOString(),
            'movie' => $this->movie, 'metadata_status' => $this->metadata_status];
    }
}

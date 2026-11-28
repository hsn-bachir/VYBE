<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DiscoveredPersonResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['member' => new PublicProfileResource($this->resource),
            'relationship' => new FollowRelationshipResource($this->relationship)];
    }
}

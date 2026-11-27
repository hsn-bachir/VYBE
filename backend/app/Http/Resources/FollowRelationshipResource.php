<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FollowRelationshipResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['target_id' => (int) $this->resource['target_id'], 'is_following' => (bool) $this->resource['is_following'],
            'can_follow' => (bool) $this->resource['can_follow'], 'can_unfollow' => (bool) $this->resource['can_unfollow']];
    }
}

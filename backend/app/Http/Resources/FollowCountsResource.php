<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class FollowCountsResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['followers_count' => (int) $this->resource['followers_count'],
            'following_count' => (int) $this->resource['following_count']];
    }
}

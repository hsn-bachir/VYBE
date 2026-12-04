<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ActivityPrivacyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['share_reviews' => (bool) $this->resource['share_reviews'],
            'share_ratings' => (bool) $this->resource['share_ratings'],
            'share_collections' => (bool) $this->resource['share_collections'],
            'share_watched' => (bool) $this->resource['share_watched'],
            'can_enable_sharing' => (bool) $this->resource['can_enable_sharing']];
    }
}

<?php

namespace App\Http\Resources;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class SocialNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if ($this->kind === 'report_reviewed') {
            return ['id' => (string) $this->id, 'kind' => 'report_reviewed',
                'created_at' => Carbon::parse($this->created_at)->utc()->toISOString(),
                'read_at' => $this->read_at === null ? null : Carbon::parse($this->read_at)->utc()->toISOString()];
        }
        $actor = new User;
        $actor->setRawAttributes(['id' => $this->actor_id, 'username' => $this->username, 'avatar_url' => $this->avatar_url]);

        return ['id' => (string) $this->id, 'kind' => $this->kind,
            'actor' => (new PublicProfileResource($actor))->toArray($request),
            'created_at' => Carbon::parse($this->created_at)->utc()->toISOString(),
            'read_at' => $this->read_at === null ? null : Carbon::parse($this->read_at)->utc()->toISOString()];
    }
}

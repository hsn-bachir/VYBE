<?php

namespace App\Http\Resources;

use App\Models\User;
use App\Services\MovieNights\MovieNightNotificationService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Carbon;

class SocialNotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        if (in_array($this->kind, MovieNightNotificationService::KINDS, true)) {
            return ['id' => (string) $this->id, 'kind' => $this->kind,
                'created_at' => Carbon::parse($this->created_at)->utc()->toISOString(),
                'read_at' => $this->read_at === null ? null : Carbon::parse($this->read_at)->utc()->toISOString(),
                'movie_night' => ['id' => (int) $this->night_id, 'title' => $this->night_title,
                    'starts_at' => Carbon::parse($this->night_starts_at, 'UTC')->utc()->toISOString(),
                    'timezone' => $this->night_timezone, 'status' => $this->night_status,
                    'can_view_details' => (int) $this->night_host === (int) $request->user()->id || $this->night_rsvp === 'accepted']];
        }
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

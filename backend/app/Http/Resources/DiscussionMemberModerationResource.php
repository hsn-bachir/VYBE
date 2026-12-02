<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DiscussionMemberModerationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'room_id' => $this->discussion_room_id,
            'user' => $this->user ? ['id' => $this->user->id, 'username' => $this->user->username] : null,
            'status' => $this->status,
            'joined_at' => $this->joined_at?->toISOString(),
            'left_at' => $this->left_at?->toISOString(),
            'moderated_at' => $this->moderated_at?->toISOString(),
        ];
    }
}

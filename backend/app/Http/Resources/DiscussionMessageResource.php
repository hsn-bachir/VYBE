<?php

namespace App\Http\Resources;

use App\Models\DiscussionMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DiscussionMessageResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $visible = $this->visibility === DiscussionMessage::VISIBILITY_VISIBLE;

        return [
            'id' => $this->id,
            'room_id' => $this->discussion_room_id,
            'visibility' => $this->visibility,
            'body' => $this->when($visible, $this->body),
            'client_nonce' => $this->when($visible, $this->client_nonce),
            'author' => $this->when($visible, $this->author ? [
                'id' => $this->author->id,
                'username' => $this->author->username,
                'avatar_url' => $this->author->avatar_url,
            ] : null),
            'hidden_at' => $this->when(! $visible, $this->hidden_at?->toISOString()),
            'created_at' => $this->created_at?->toISOString(),
        ];
    }
}

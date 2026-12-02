<?php

namespace App\Http\Resources;

use App\Models\DiscussionRoom;
use App\Models\DiscussionRoomMember;
use App\Services\DiscussionRealtime;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DiscussionRoomResource extends JsonResource
{
    public function __construct(DiscussionRoom $resource, private ?DiscussionRoomMember $membership = null)
    {
        parent::__construct($resource);
    }

    public function toArray(Request $request): array
    {
        $realtime = app(DiscussionRealtime::class);
        $configured = $realtime->configured();
        $canSend = $this->membership?->status === DiscussionRoomMember::STATUS_ACTIVE
            && $this->membership->left_at === null
            && $this->status === DiscussionRoom::STATUS_OPEN
            && $request->user()?->canWriteCommunity();

        return [
            'id' => $this->id,
            'tmdb_id' => $this->tmdb_id,
            'status' => $this->status,
            'membership' => $this->membership ? [
                'status' => $this->membership->status,
                'joined_at' => $this->membership->joined_at?->toISOString(),
                'can_send' => $canSend,
            ] : null,
            'realtime' => [
                'configured' => $configured,
                'transport' => $configured ? 'reverb' : null,
                'channel' => $configured ? $realtime->channel((int) $this->id) : null,
                // Core cannot truthfully infer a browser's current socket state.
                'connection_state' => $configured ? 'client_required' : 'disabled',
            ],
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }
}

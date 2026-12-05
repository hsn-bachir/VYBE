<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscussionRoomMember extends Model
{
    public const STATUS_ACTIVE = 'active';

    public const STATUS_MUTED = 'muted';

    public const STATUS_BANNED = 'banned';

    protected $fillable = [
        'discussion_room_id', 'user_id', 'status', 'joined_at', 'left_at',
        'moderated_at', 'moderated_by', 'moderation_reason',
    ];

    protected function casts(): array
    {
        return ['joined_at' => 'datetime', 'left_at' => 'datetime', 'moderated_at' => 'datetime'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(DiscussionRoom::class, 'discussion_room_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function moderator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'moderated_by');
    }
}

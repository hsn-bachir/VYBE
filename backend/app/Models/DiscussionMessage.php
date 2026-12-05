<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscussionMessage extends Model
{
    public const VISIBILITY_VISIBLE = 'visible';

    public const VISIBILITY_HIDDEN = 'hidden';

    protected $fillable = [
        'discussion_room_id', 'user_id', 'body', 'client_nonce', 'visibility',
        'hidden_at', 'hidden_by', 'moderation_reason',
    ];

    protected function casts(): array
    {
        return ['hidden_at' => 'datetime'];
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(DiscussionRoom::class, 'discussion_room_id');
    }

    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    public function hiddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'hidden_by');
    }
}

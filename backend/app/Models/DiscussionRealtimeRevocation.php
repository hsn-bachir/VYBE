<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DiscussionRealtimeRevocation extends Model
{
    protected $fillable = [
        'scope_key', 'user_id', 'discussion_room_id', 'attempts', 'last_error_code',
    ];

    public function room(): BelongsTo
    {
        return $this->belongsTo(DiscussionRoom::class, 'discussion_room_id');
    }
}

<?php

use App\Models\User;
use App\Services\DiscussionChannelAuthorizer;
use Illuminate\Support\Facades\Broadcast;

Broadcast::channel('discussion.room.{roomId}', function (User $user, int $roomId): array|false {
    return app(DiscussionChannelAuthorizer::class)->authorize($user, $roomId);
}, ['guards' => ['web']]);

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Discussions\ModerateDiscussionMemberRequest;
use App\Http\Requests\Discussions\ModerateDiscussionMessageRequest;
use App\Http\Requests\Discussions\ModerateDiscussionRoomRequest;
use App\Http\Resources\DiscussionMemberModerationResource;
use App\Http\Resources\DiscussionMessageResource;
use App\Http\Resources\DiscussionRoomResource;
use App\Services\DiscussionModerationService;

class DiscussionModerationController extends Controller
{
    public function __construct(private DiscussionModerationService $moderation) {}

    public function message(ModerateDiscussionMessageRequest $request): DiscussionMessageResource
    {
        return new DiscussionMessageResource($this->moderation->message(
            $request->user(),
            (int) $request->validated('message'),
            $request->validated('visibility'),
            $request->validated('reason'),
        ));
    }

    public function member(ModerateDiscussionMemberRequest $request): DiscussionMemberModerationResource
    {
        return new DiscussionMemberModerationResource($this->moderation->member(
            $request->user(),
            (int) $request->validated('room'),
            (int) $request->validated('user'),
            $request->validated('status'),
            $request->validated('reason'),
        ));
    }

    public function room(ModerateDiscussionRoomRequest $request): DiscussionRoomResource
    {
        return new DiscussionRoomResource($this->moderation->room(
            $request->user(),
            (int) $request->validated('room'),
            $request->validated('status'),
            $request->validated('reason'),
        ));
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Discussions\DiscussionHistoryRequest;
use App\Http\Requests\Discussions\DiscussionRoomRequest;
use App\Http\Requests\Discussions\JoinDiscussionRoomRequest;
use App\Http\Requests\Discussions\StoreDiscussionMessageRequest;
use App\Http\Resources\DiscussionMessageResource;
use App\Http\Resources\DiscussionRoomResource;
use App\Services\DiscussionRoomService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class DiscussionRoomController extends Controller
{
    public function __construct(private DiscussionRoomService $rooms) {}

    public function join(JoinDiscussionRoomRequest $request): JsonResponse
    {
        [$room, $membership, $created] = $this->rooms->join($request->user(), (int) $request->validated('tmdb_id'));

        return (new DiscussionRoomResource($room, $membership))->response()->setStatusCode($created ? 201 : 200);
    }

    public function show(DiscussionRoomRequest $request): DiscussionRoomResource
    {
        [$room, $membership] = $this->rooms->room($request->user(), (int) $request->validated('room'));

        return new DiscussionRoomResource($room, $membership);
    }

    public function history(DiscussionHistoryRequest $request): AnonymousResourceCollection
    {
        $result = $this->rooms->history(
            $request->user(),
            (int) $request->validated('room'),
            $request->filled('before_id') ? (int) $request->validated('before_id') : null,
            $request->filled('after_id') ? (int) $request->validated('after_id') : null,
            (int) $request->validated('limit', 30),
            $request->validated('ids', []),
        );

        return DiscussionMessageResource::collection($result['messages'])->additional(['meta' => $result['meta']]);
    }

    public function send(StoreDiscussionMessageRequest $request): JsonResponse
    {
        [$message, $replay] = $this->rooms->send(
            $request->user(),
            (int) $request->validated('room'),
            $request->validated('body'),
            $request->validated('client_nonce'),
        );

        return (new DiscussionMessageResource($message))->additional(['meta' => ['idempotent_replay' => $replay]])
            ->response()->setStatusCode($replay ? 200 : 201);
    }

    public function leave(DiscussionRoomRequest $request): Response
    {
        $this->rooms->leave($request->user(), (int) $request->validated('room'));

        return response()->noContent();
    }
}

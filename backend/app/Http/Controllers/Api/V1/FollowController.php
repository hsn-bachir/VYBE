<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Follows\FollowTargetRequest;
use App\Http\Requests\Follows\ListFollowsRequest;
use App\Http\Resources\FollowCountsResource;
use App\Http\Resources\FollowRelationshipResource;
use App\Http\Resources\PublicProfileResource;
use App\Services\FollowService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class FollowController extends Controller
{
    public function __construct(private FollowService $follows) {}

    public function counts(FollowTargetRequest $request): FollowCountsResource
    {
        return new FollowCountsResource($this->follows->counts((int) $request->validated('id')));
    }

    public function index(ListFollowsRequest $request): AnonymousResourceCollection
    {
        $result = $this->follows->listing((int) $request->validated('id'), $request->routeIs('follows.followers'),
            (int) $request->validated('page', 1), (int) $request->validated('per_page', 20));

        return PublicProfileResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }

    public function show(FollowTargetRequest $request): FollowRelationshipResource
    {
        return new FollowRelationshipResource($this->follows->relationship($request->user(), (int) $request->validated('id')));
    }

    public function put(FollowTargetRequest $request): FollowRelationshipResource
    {
        return new FollowRelationshipResource($this->follows->change($request->user(), (int) $request->validated('id'), true));
    }

    public function destroy(FollowTargetRequest $request): Response
    {
        $this->follows->change($request->user(), (int) $request->validated('id'), false);

        return response()->noContent();
    }
}

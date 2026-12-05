<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Activity\FeedRequest;
use App\Http\Requests\Activity\PublicActivityRequest;
use App\Http\Resources\ActivityResource;
use App\Services\ActivityReadService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class ActivityController extends Controller
{
    public function everyone(FeedRequest $request, ActivityReadService $service): AnonymousResourceCollection
    {
        $result = $service->everyone((int) $request->validated('per_page', 20), $request->boundary(), $request->validated('kind'));

        return ActivityResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }

    public function following(FeedRequest $request, ActivityReadService $service): AnonymousResourceCollection
    {
        $result = $service->following($request->user(), (int) $request->validated('per_page', 20), $request->boundary(), $request->validated('kind'));

        return ActivityResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }

    public function profile(PublicActivityRequest $request, ActivityReadService $service): AnonymousResourceCollection
    {
        $result = $service->profile((int) $request->validated('id'), (int) $request->validated('per_page', 20), $request->boundary(), $request->validated('kind'));

        return ActivityResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }
}

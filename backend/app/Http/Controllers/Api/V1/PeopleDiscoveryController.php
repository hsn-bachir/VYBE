<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Follows\DiscoverPeopleRequest;
use App\Http\Resources\DiscoveredPersonResource;
use App\Services\FollowService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PeopleDiscoveryController extends Controller
{
    public function __invoke(DiscoverPeopleRequest $request, FollowService $follows): AnonymousResourceCollection
    {
        $result = $follows->discover($request->user(), $request->validated('q'),
            (int) $request->validated('page', 1), (int) $request->validated('per_page', 20));

        return DiscoveredPersonResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }
}

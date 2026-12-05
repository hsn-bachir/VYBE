<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Activity\ReadActivityPrivacyRequest;
use App\Http\Requests\Activity\UpdateActivityPrivacyRequest;
use App\Http\Resources\ActivityPrivacyResource;
use App\Services\ActivityPrivacyService;

class ActivityPrivacyController extends Controller
{
    public function show(ReadActivityPrivacyRequest $request, ActivityPrivacyService $service): ActivityPrivacyResource
    {
        return new ActivityPrivacyResource($service->read($request->user()));
    }

    public function update(UpdateActivityPrivacyRequest $request, ActivityPrivacyService $service): ActivityPrivacyResource
    {
        return new ActivityPrivacyResource($service->update($request->user(), $request->validated()));
    }
}

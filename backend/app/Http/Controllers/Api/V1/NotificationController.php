<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Notifications\NotificationRequest;
use App\Http\Resources\SocialNotificationResource;
use App\Services\SocialNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class NotificationController extends Controller
{
    public function index(NotificationRequest $request, SocialNotificationService $service): AnonymousResourceCollection
    {
        $result = $service->history($request->user(), (int) $request->validated('per_page', 20), $request->validated('before_id'), $request->validated('category', 'all'));

        return SocialNotificationResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }

    public function unread(NotificationRequest $request, SocialNotificationService $service): JsonResponse
    {
        return response()->json(['data' => $service->unread($request->user())]);
    }

    public function read(NotificationRequest $request, SocialNotificationService $service): Response
    {
        $service->read($request->user(), $request->validated('id'));

        return response()->noContent();
    }

    public function readAll(NotificationRequest $request, SocialNotificationService $service): Response
    {
        $service->read($request->user(), $request->validated('through_id'), true);

        return response()->noContent();
    }
}

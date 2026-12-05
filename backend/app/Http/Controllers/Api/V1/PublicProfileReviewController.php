<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Reviews\PublicProfileReviewsRequest;
use App\Http\Resources\PublicProfileReviewResource;
use App\Services\ReviewService;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class PublicProfileReviewController extends Controller
{
    public function __invoke(PublicProfileReviewsRequest $request, ReviewService $reviews): AnonymousResourceCollection
    {
        $result = $reviews->publicListing((int) $request->validated('id'), (int) $request->validated('page', 1), (int) $request->validated('per_page', 20));

        return PublicProfileReviewResource::collection($result['entries'])->additional(['meta' => $result['meta']]);
    }
}

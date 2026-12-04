<?php

namespace App\Http\Controllers\Api\V1;

use App\Services\Recommendations\SocialRecommendations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SocialRecommendationController
{
    public function __invoke(Request $request, SocialRecommendations $recommendations): JsonResponse
    {
        return response()->json($recommendations->feed($request->user()))
            ->header('Cache-Control', 'no-store, private');
    }
}

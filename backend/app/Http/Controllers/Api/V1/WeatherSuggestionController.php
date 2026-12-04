<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\LocationRequest;
use App\Http\Requests\Weather\CitySearchRequest;
use App\Integrations\Weather\OpenMeteoClient;
use App\Services\Recommendations\WeatherSuggestionService;
use Illuminate\Http\JsonResponse;

class WeatherSuggestionController
{
    public function cities(CitySearchRequest $request, OpenMeteoClient $weather): JsonResponse
    {
        return response()->json(['data' => array_map(fn (array $city) => array_intersect_key($city,
            array_flip(['id', 'name', 'country', 'region', 'label'])), $weather->cities($request->validated('query')))]);
    }

    public function suggestions(LocationRequest $request, OpenMeteoClient $weather, WeatherSuggestionService $service): JsonResponse
    {
        $location = $request->resolveLocation($weather);
        if ($location === null) {
            return response()->json(['message' => 'City not found.', 'code' => 'CITY_NOT_FOUND'], 404);
        }

        return response()->json($service->suggestions($request->user(), $location));
    }
}

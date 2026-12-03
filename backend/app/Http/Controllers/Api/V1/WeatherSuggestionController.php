<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Weather\CitySearchRequest;
use App\Http\Requests\Weather\WeatherSuggestionsRequest;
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

    public function suggestions(WeatherSuggestionsRequest $request, WeatherSuggestionService $service): JsonResponse
    {
        $result = $service->suggestions($request->user(), (int) $request->validated('city_id'));

        return $result === null ? response()->json(['message' => 'City not found.', 'code' => 'CITY_NOT_FOUND'], 404)
            : response()->json($result);
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\ConciergeRequest;
use App\Integrations\MovieCatalog\CatalogFailure;
use App\Integrations\Weather\WeatherUnavailable;
use App\Services\Recommendations\ConciergeIntent;
use App\Services\Recommendations\MovieConcierge;
use App\Support\DeviceLocation;
use Illuminate\Http\JsonResponse;

class ConciergeController
{
    public function __invoke(ConciergeRequest $request, ConciergeIntent $interpreter, MovieConcierge $concierge): JsonResponse
    {
        $movie = $request->validated('context_movie_id');
        $intent = $interpreter->interpret($request->validated('prompt'), $request->validated('context', []), $movie !== null);
        if ($intent === null) {
            return $this->unavailable('The AI provider could not interpret your request. Try again shortly.', 'CONCIERGE_AI_UNAVAILABLE');
        }

        try {
            $city = $request->validated('city_id');
            $coordinates = $request->validated('device_location');
            $result = $concierge->search($request->user(), $intent, $city === null ? null : (int) $city,
                $coordinates === null ? null : DeviceLocation::fromValidated($coordinates),
                $movie === null ? null : (int) $movie);
        } catch (CatalogFailure|WeatherUnavailable) {
            return $this->unavailable('A movie or weather source is temporarily unavailable. Try again shortly.', 'CONCIERGE_SOURCE_UNAVAILABLE');
        }

        return response()->json(['data' => $result, 'meta' => ['interpreter' => $interpreter->usesProvider() ? 'ai' : 'basic']])
            ->header('Cache-Control', 'no-store, private');
    }

    private function unavailable(string $message, string $code): JsonResponse
    {
        return response()->json(compact('message', 'code'), 503)->header('Cache-Control', 'no-store, private');
    }
}

<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Places\NearbyCinemasRequest;
use App\Integrations\Places\GeoapifyClient;
use App\Integrations\Weather\OpenMeteoClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class NearbyCinemaController
{
    public function index(NearbyCinemasRequest $request, OpenMeteoClient $cities, GeoapifyClient $places): JsonResponse
    {
        $city = $cities->cityById((int) $request->validated('city_id'));
        if ($city === null) {
            return response()->json(['message' => 'City not found.', 'code' => 'CITY_NOT_FOUND'], 404);
        }

        return response()->json(['data' => [
            'city' => ['id' => $city['id'], 'name' => $city['name'], 'label' => $city['label']],
            'cinemas' => $places->cinemas($city),
        ], 'meta' => [
            'radius_m' => GeoapifyClient::RADIUS_METERS,
            'attribution' => 'Places and map: Geoapify; map data: OpenStreetMap contributors and OpenMapTiles.',
        ]]);
    }

    public function map(NearbyCinemasRequest $request, OpenMeteoClient $cities, GeoapifyClient $places): Response|JsonResponse
    {
        $city = $cities->cityById((int) $request->validated('city_id'));
        if ($city === null) {
            return response()->json(['message' => 'City not found.', 'code' => 'CITY_NOT_FOUND'], 404);
        }
        $cinemas = $places->cinemas($city);
        if ($cinemas === []) {
            return response()->json(['message' => 'No cinemas to map.', 'code' => 'NO_CINEMAS'], 404);
        }

        return response($places->staticMap($city['id'], $cinemas), 200, [
            'Content-Type' => 'image/png', 'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'no-store, private',
        ]);
    }
}

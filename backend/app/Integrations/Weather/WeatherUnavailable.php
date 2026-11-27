<?php

namespace App\Integrations\Weather;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class WeatherUnavailable extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('Weather provider unavailable');
    }

    public function render(): JsonResponse
    {
        return response()->json(['message' => 'Weather is temporarily unavailable.', 'code' => 'WEATHER_UNAVAILABLE'], 503)
            ->header('Cache-Control', 'no-store, private');
    }

    public function report(): bool
    {
        return false;
    }
}

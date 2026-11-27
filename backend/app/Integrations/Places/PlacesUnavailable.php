<?php

namespace App\Integrations\Places;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class PlacesUnavailable extends RuntimeException
{
    public function __construct(private readonly bool $rateLimited = false)
    {
        parent::__construct('Places provider unavailable');
    }

    public function render(): JsonResponse
    {
        return response()->json($this->rateLimited
            ? ['message' => 'Cinema search is temporarily rate limited. Try again later.', 'code' => 'PLACES_RATE_LIMITED']
            : ['message' => 'Cinema search is temporarily unavailable.', 'code' => 'PLACES_UNAVAILABLE'],
            $this->rateLimited ? 429 : 503)->header('Cache-Control', 'no-store, private');
    }

    public function report(): bool
    {
        return false;
    }
}

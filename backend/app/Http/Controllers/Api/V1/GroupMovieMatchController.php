<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\MovieNights\GroupMatchConsentRequest;
use App\Http\Requests\MovieNights\ShowMovieNightRequest;
use App\Services\MovieNights\GroupMovieMatch;
use Illuminate\Http\JsonResponse;

class GroupMovieMatchController extends Controller
{
    public function __construct(private GroupMovieMatch $match) {}

    public function index(ShowMovieNightRequest $request): JsonResponse
    {
        return $this->privateResponse($this->match->suggest($request->user(), (int) $request->validated('night')));
    }

    public function consent(ShowMovieNightRequest $request): JsonResponse
    {
        return $this->privateResponse(['data' => ['enabled' => $this->match->consent($request->user(), (int) $request->validated('night'))]]);
    }

    public function updateConsent(GroupMatchConsentRequest $request): JsonResponse
    {
        return $this->privateResponse(['data' => ['enabled' => $this->match->consent(
            $request->user(), (int) $request->validated('night'), $request->boolean('enabled'),
        )]]);
    }

    private function privateResponse(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'private, no-store');
    }
}

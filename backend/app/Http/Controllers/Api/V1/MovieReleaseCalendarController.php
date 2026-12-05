<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Movies\ShowMovieRequest;
use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Services\Calendar\MovieReleaseCalendar;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class MovieReleaseCalendarController extends Controller
{
    public function __invoke(
        ShowMovieRequest $request,
        MovieCatalogClient $catalog,
        MovieReleaseCalendar $calendar,
    ): Response|JsonResponse {
        $tmdbId = (int) $request->validated('tmdb_id');
        $movie = $catalog->details($tmdbId)['data'];
        if (! $calendar->isFutureRelease($movie['release_date'])) {
            return response()->json([
                'message' => 'This movie does not have a future release date.',
                'code' => 'RELEASE_CALENDAR_UNAVAILABLE',
            ], 409)->header('Cache-Control', 'no-store, private');
        }

        $content = $calendar->make($tmdbId, $movie['title'], $movie['release_date']);

        return response($content, 200, [
            'Cache-Control' => 'no-store, private',
            'Content-Disposition' => 'attachment; filename="vybe-movie-'.$tmdbId.'-release.ics"',
            'Content-Type' => 'text/calendar; charset=UTF-8',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}

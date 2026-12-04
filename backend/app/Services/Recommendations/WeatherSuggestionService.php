<?php

namespace App\Services\Recommendations;

use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Integrations\Weather\OpenMeteoClient;
use App\Models\User;

class WeatherSuggestionService
{
    public function __construct(private OpenMeteoClient $weather, private WeatherEditorial $editorial,
        private MovieCatalogClient $catalog, private PreferenceService $preferences) {}

    public function suggestions(User $user, int $cityId): ?array
    {
        $city = $this->weather->cityById($cityId);
        if ($city === null) {
            return null;
        }
        $current = $this->weather->current($city);
        $editorial = $this->editorial->forCode($current['code']);
        $listing = $this->catalog->discover(['category' => 'popular', 'page' => 1,
            'sort' => 'popularity.desc', 'genres' => $editorial['genres'], 'genre_match' => 'any']);
        // Fetch the owner's authoritative exclusions after the Catalog call. Never cache this payload.
        $candidates = array_slice($listing['data'], 0, 20);
        $excluded = $this->preferences->excludedCandidates($user, array_column($candidates, 'tmdb_id'));
        $movies = array_values(array_filter($candidates,
            fn (array $movie) => ! isset($excluded[$movie['tmdb_id']]) && ! empty($movie['poster_path'])));

        return ['data' => ['city' => ['id' => $city['id'], 'name' => $city['name'], 'label' => $city['label']],
            'weather' => ['condition' => $editorial['condition'], 'observed_at' => $current['observed_at'],
                'reason' => $editorial['reason'], 'genres' => $editorial['genres']],
            'movies' => array_slice($movies, 0, 6)], 'meta' => ['attribution' => 'Weather and geocoding: Open-Meteo; locations: GeoNames.']];
    }
}

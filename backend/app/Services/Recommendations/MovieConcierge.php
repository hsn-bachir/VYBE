<?php

namespace App\Services\Recommendations;

use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Integrations\Weather\OpenMeteoClient;
use App\Models\User;
use Illuminate\Support\Str;

class MovieConcierge
{
    public function __construct(
        private MovieCatalogClient $catalog,
        private RecommendationService $recommendations,
        private OpenMeteoClient $weather,
        private WeatherEditorial $editorial,
    ) {}

    public function search(User $user, array $intent, ?int $cityId): array
    {
        $mode = $intent['mode'];
        $notes = $intent['limited'] ? ['Some requested details, such as plot specifics or streaming availability, could not be verified.'] : [];
        if ($mode === 'unsupported') {
            return ['message' => 'Try a movie title, a genre, an actor or director, or a viewing preference.', 'movies' => [], 'notes' => $notes];
        }
        foreach ([['year_from', 'year_to'], ['runtime_min', 'runtime_max']] as [$min, $max]) {
            if ($intent[$min] !== null && $intent[$max] !== null && $intent[$min] > $intent[$max]) {
                return ['message' => 'Those bounds conflict. Try a wider year or runtime range.', 'movies' => [], 'notes' => $notes];
            }
        }

        if ($mode === 'weather') {
            $city = $cityId === null ? null : $this->weather->cityById($cityId);
            if ($city === null) {
                return ['message' => 'Choose a city in For You to use current weather, or describe the mood you want.', 'movies' => [], 'notes' => $notes];
            }
            $weather = $this->weather->current($city);
            $editorial = $this->editorial->forCode($weather['code']);
            if ($intent['genres'] === []) {
                $intent['genres'] = array_keys(array_intersect(ConciergeIntent::GENRES, $editorial['genres']));
            }
            $notes[] = $editorial['condition'].' in '.$city['name'].'. Weather from Open-Meteo.';
            $intent['unwatched'] = true;
            $mode = 'discover';
        }

        $subject = trim((string) $intent['subject']);
        if (in_array($mode, ['title', 'similar', 'actor', 'director'], true) && $subject === '') {
            return ['message' => 'Which movie or contributor did you mean?', 'movies' => [], 'notes' => $notes];
        }

        if ($mode !== 'discover' && ($intent['runtime_min'] !== null || $intent['runtime_max'] !== null || $intent['genres'] !== [])) {
            $notes[] = 'Genre and runtime filters are available for Discover requests. These results use the other supported filters.';
        }
        if (in_array($mode, ['actor', 'director'], true)) {
            $notes[] = 'For shared names, the lookup uses a clearly more prominent exact match when available, then verifies the role in movie credits.';
        }
        if ($mode === 'similar') {
            $matched = array_values(array_filter($this->catalog->search($subject, 1)['data'],
                fn (array $movie) => Str::lower($movie['title']) === Str::lower($subject)));
            if (count($matched) !== 1) {
                return ['message' => 'I could not identify one exact Catalog match. Try another reference title.', 'movies' => [], 'notes' => $notes];
            }
            $movies = $this->catalog->experience($matched[0]['tmdb_id'])['data']['related'];
        } elseif ($mode === 'favorites') {
            $collection = $user->collections()->where('system_key', 'favorites')->first();
            $reference = $collection?->movies()->latest('id')->value('tmdb_id');
            if ($reference === null) {
                return ['message' => 'Add a movie to Favorites first, or name a reference movie.', 'movies' => [], 'notes' => $notes];
            }
            $movies = $this->catalog->experience((int) $reference)['data']['related'];
            $intent['unwatched'] = true;
        } else {
            $movies = match ($mode) {
                'discover' => $this->discover($intent),
                'title' => $this->catalog->search($subject, 1)['data'],
                'actor', 'director' => $this->catalog->contributor($subject, $mode)['data'],
                'personal' => array_merge(...array_column($this->recommendations->feed($user)['data']['sections'], 'movies')),
            };
        }

        $movies = array_slice($movies, 0, 50);
        $watched = $intent['unwatched'] && $movies !== []
            ? array_fill_keys($user->watchedMovies()->whereIn('tmdb_id', array_column($movies, 'tmdb_id'))->pluck('tmdb_id')->all(), true)
            : [];
        $excluded = array_map(fn (string $title) => Str::lower(trim($title)), $intent['exclude_titles']);
        $results = [];
        foreach ($movies as $movie) {
            $year = $movie['release_date'] === null ? null : (int) substr($movie['release_date'], 0, 4);
            if (isset($watched[$movie['tmdb_id']]) || in_array(Str::lower($movie['title']), $excluded, true)
                || ($intent['year_from'] !== null && ($year === null || $year < $intent['year_from']))
                || ($intent['year_to'] !== null && ($year === null || $year > $intent['year_to']))
                || ($intent['rating_min'] !== null && ($movie['tmdb_rating'] === null || $movie['tmdb_rating'] < $intent['rating_min']))) {
                continue;
            }
            $results[$movie['tmdb_id']] ??= $movie;
            if (count($results) === 8) {
                break;
            }
        }

        return ['message' => $results === [] ? 'No verified movies matched in this search. Try broadening the request.' : 'Here are your Catalog matches.',
            'movies' => array_values($results), 'notes' => $notes];
    }

    private function discover(array $intent): array
    {
        $filters = ['category' => 'popular', 'page' => 1, 'sort' => 'popularity.desc'];
        if ($intent['genres'] !== []) {
            $filters['genres'] = array_values(array_unique(array_map(fn ($name) => ConciergeIntent::GENRES[$name], $intent['genres'])));
            sort($filters['genres']);
            $filters['genre_match'] = 'any';
        }
        foreach (['year_from', 'year_to', 'rating_min', 'runtime_min', 'runtime_max'] as $field) {
            if ($intent[$field] !== null) {
                $filters[$field] = $field === 'rating_min' ? (float) $intent[$field] : (int) $intent[$field];
            }
        }

        return $this->catalog->discover($filters)['data'];
    }
}

<?php

namespace App\Services\Recommendations;

use App\Integrations\MovieCatalog\CatalogFailure;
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

    public function search(User $user, array $intent, ?int $cityId, ?array $deviceLocation = null, ?int $movieId = null): array
    {
        $mode = $intent['mode'];
        $reference = null;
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
            $city = $deviceLocation ?? ($cityId === null ? null : $this->weather->cityById($cityId));
            if ($city === null) {
                return ['message' => 'Set a location in Discover → Weather Picks to use current weather, or describe the mood you want.', 'movies' => [], 'notes' => $notes];
            }
            $weather = $this->weather->current($city);
            $editorial = $this->editorial->forCode($weather['code']);
            if ($intent['genres'] === []) {
                $intent['genres'] = array_keys(array_intersect(ConciergeIntent::GENRES, $editorial['genres']));
            }
            $notes[] = $editorial['condition'].($deviceLocation ? ' near your approximate device location' : ' in '.$city['name']).'. Weather from Open-Meteo.';
            $intent['unwatched'] = true;
            $mode = 'discover';
        }

        $subject = trim((string) $intent['subject']);
        if (in_array($mode, ['title', 'similar', 'actor', 'director'], true) && $subject === '') {
            return ['message' => 'Which movie or contributor did you mean?', 'movies' => [], 'notes' => $notes];
        }

        if (! in_array($mode, ['discover', 'context_shorter', 'context_similar'], true) && ($intent['runtime_min'] !== null || $intent['runtime_max'] !== null || $intent['genres'] !== [])) {
            $notes[] = 'Genre and runtime filters are available for Discover requests. These results use the other supported filters.';
        }
        if (in_array($mode, ['actor', 'director'], true)) {
            $notes[] = 'For shared names, the lookup uses a clearly more prominent exact match when available, then verifies the role in movie credits.';
        }
        if (str_starts_with($mode, 'context_')) {
            $exactReference = $subject === '' ? null : $this->referenceByTitle($subject);
            $referenceId = $exactReference['tmdb_id'] ?? ($subject === '' ? $movieId : null);
            if ($referenceId === null) {
                return ['message' => $subject === '' ? 'Open a movie or tell me its exact title to use it as a reference.'
                    : 'I could not identify one exact Catalog match for that title. Include the release year if there are multiple matches.', 'movies' => [], 'notes' => $notes];
            }
            try {
                $reference = $exactReference === null || $this->usesReferenceRuntimeOrGenres($intent)
                    ? $this->catalog->details($referenceId)['data']
                    : $exactReference;
                $movies = $this->contextMovies($reference, $intent, $notes);
            } catch (CatalogFailure $failure) {
                if (! $failure->isNotFound()) {
                    throw $failure;
                }

                return ['message' => 'That movie context is unavailable. Open another movie or name a title.', 'movies' => [], 'notes' => $notes];
            }
        } elseif ($mode === 'similar') {
            $reference = $this->referenceByTitle($subject);
            if ($reference === null) {
                return ['message' => 'I could not identify one exact Catalog match. Try the title with its release year.', 'movies' => [], 'notes' => $notes];
            }
            $movies = $this->catalog->experience($reference['tmdb_id'])['data']['related'];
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
            if ($mode === 'title') {
                $reference = $this->exactMovie($movies, $subject);
            }
        }

        $movies = array_slice($movies, 0, 50);
        $watched = $intent['unwatched'] && $movies !== []
            ? array_fill_keys($user->watchedMovies()->whereIn('tmdb_id', array_column($movies, 'tmdb_id'))->pluck('tmdb_id')->all(), true)
            : [];
        $excluded = array_map(fn (string $title) => Str::lower(trim($title)), $intent['exclude_titles']);
        $results = [];
        foreach ($movies as $movie) {
            if ($mode !== 'title' && $movie['tmdb_id'] === ($reference['tmdb_id'] ?? null)) {
                continue;
            }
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
            'movies' => array_values($results), 'notes' => $notes]
            + ($reference === null ? [] : ['reference_movie' => array_intersect_key($reference, ['tmdb_id' => true, 'title' => true])]);
    }

    private function referenceByTitle(string $subject): ?array
    {
        $year = null;
        $title = $subject;
        if (preg_match('/^(.+?)\s*\(((?:18|19|20|21)\d{2})\)$/u', $subject, $parts)) {
            [, $title, $year] = $parts;
        }

        return $this->exactMovie($this->catalog->search($title, 1)['data'], $title, $year);
    }

    private function exactMovie(array $movies, string $title, ?string $year = null): ?array
    {
        $matches = array_values(array_filter($movies, fn (array $movie) => Str::lower($movie['title']) === Str::lower($title)
            && ($year === null || str_starts_with($movie['release_date'] ?? '', $year.'-'))));

        return count($matches) === 1 ? $matches[0] : null;
    }

    private function contextMovies(array $movie, array $intent, array &$notes): array
    {
        $id = $movie['tmdb_id'];
        $title = $movie['title'];
        $mode = $intent['mode'];
        if ($this->usesReferenceRuntimeOrGenres($intent)) {
            if ($mode === 'context_shorter' && ($movie['runtime'] ?? 0) <= 1) {
                $notes[] = 'The reference runtime is unavailable. These are related movies.';

                return $this->catalog->experience($id)['data']['related'];
            }
            if ($mode === 'context_shorter') {
                $intent['runtime_max'] = min($movie['runtime'] - 1, $intent['runtime_max'] ?? 600);
            }
            $intent['genres'] = $intent['genres'] ?: array_slice(array_keys(array_intersect(ConciergeIntent::GENRES, array_column($movie['genres'], 'id'))), 0, 5);
            if ($intent['runtime_min'] > $intent['runtime_max'] && $intent['runtime_max'] !== null) {
                $notes[] = 'The requested runtime range conflicts with the reference movie.';

                return [];
            }
            $notes[] = "Discover picks inspired by {$title}'s genres, using the requested runtime.";

            return $this->discover($intent);
        }
        $experience = $this->catalog->experience($id)['data'];
        if ($mode === 'context_similar') {
            $notes[] = 'Related movies from the Catalog for '.$title.'.';

            return $experience['related'];
        }

        $role = $mode === 'context_director' ? 'director' : 'actor';
        $person = $experience[$role === 'director' ? 'directors' : 'cast'][0] ?? null;
        if ($person === null) {
            $notes[] = 'Catalog credits for that role are unavailable.';

            return [];
        }
        $notes[] = 'Using '.$person['name'].', the first listed '.$role.' for '.$title.'.';
        $candidates = $this->catalog->recommendationCandidates(['sources' => [['kind' => $role, 'id' => $person['tmdb_id']]], 'exclude_ids' => [$id]])['data'];

        return array_column(array_filter($candidates, fn (array $candidate) => in_array($person['tmdb_id'], array_column($candidate[$role.'s'], 'id'), true)), 'movie');
    }

    private function usesReferenceRuntimeOrGenres(array $intent): bool
    {
        return $intent['mode'] === 'context_shorter'
            || ($intent['mode'] === 'context_similar' && ($intent['runtime_min'] !== null || $intent['runtime_max'] !== null));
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

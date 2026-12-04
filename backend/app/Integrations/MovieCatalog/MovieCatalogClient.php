<?php

namespace App\Integrations\MovieCatalog;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class MovieCatalogClient
{
    public function recommendationCandidates(array $params): array
    {
        $body = $this->request('recommendation-candidates', $params, method: 'POST');
        if (Validator::make($body, ['data' => ['present', 'array', 'max:200'], 'meta.partial' => ['required', 'boolean']])->fails()
            || ! array_is_list($body['data']) || ! is_bool($body['meta']['partial'])) {
            throw new CatalogFailure;
        }
        $result = [];
        foreach ($body['data'] as $feature) {
            if (! is_array($feature) || ! is_array($feature['movie'] ?? null)) {
                throw new CatalogFailure;
            }
            $feature['movie'] = $this->movie($feature['movie']);
            foreach (['genres' => 20, 'actors' => 12, 'writers' => 8, 'directors' => 4] as $kind => $max) {
                if (Validator::make($feature, [$kind => ['present', 'array', 'max:'.$max], $kind.'.*.id' => ['required', 'integer', 'min:1', 'max:2147483647'], $kind.'.*.name' => ['required', 'string', 'max:255']])->fails()
                    || ! array_is_list($feature[$kind])) {
                    throw new CatalogFailure;
                }
                foreach ($feature[$kind] as $person) {
                    if (! is_int($person['id'])) {
                        throw new CatalogFailure;
                    }
                }
            }
            if (Validator::make($feature, ['sources' => ['present', 'array', 'max:8'], 'sources.*.kind' => ['required', 'in:genre,actor,writer,director,similar,quality'], 'sources.*.id' => ['required', 'integer', 'min:0', 'max:2147483647']])->fails() || ! array_is_list($feature['sources'])) {
                throw new CatalogFailure;
            }
            $result[$feature['movie']['tmdb_id']] = array_intersect_key($feature, array_flip(['movie', 'genres', 'actors', 'writers', 'directors', 'sources']));
        }

        return ['data' => array_values($result), 'meta' => $body['meta']];
    }

    public function popular(int $page): array
    {
        return $this->listing('popular', ['page' => $page]);
    }

    public function discover(array $params): array
    {
        return $this->listing('discover', $params);
    }

    public function search(string $query, int $page): array
    {
        return $this->listing('search', ['query' => $query, 'page' => $page]);
    }

    public function contributor(string $name, string $role): array
    {
        return $this->listing('contributor', ['name' => $name, 'role' => $role, 'page' => 1]);
    }

    public function details(int $id): array
    {
        $body = $this->request((string) $id, [], true);
        if (! is_array($body['data'] ?? null) || ! is_bool($body['meta']['stale'] ?? null)) {
            throw new CatalogFailure;
        }
        $movie = $this->movie($body['data'], true);
        if ($movie['tmdb_id'] !== $id) {
            throw new CatalogFailure;
        }

        return ['data' => $movie, 'meta' => ['stale' => $body['meta']['stale']]];
    }

    public function experience(int $id): array
    {
        $body = $this->request($id.'/experience', [], true);
        $data = $body['data'] ?? null;
        if (! is_array($data) || ($data['tmdb_id'] ?? null) !== $id || ! is_bool($body['meta']['stale'] ?? null)) {
            throw new CatalogFailure;
        }
        $rules = [
            'tagline' => ['present', 'nullable', 'string', 'max:500'],
            'trailer' => ['present', 'nullable', 'array'],
            'directors' => ['present', 'array', 'max:4'], 'cast' => ['present', 'array', 'max:12'],
            'related' => ['present', 'array', 'max:6'],
        ];
        if (Validator::make($data, $rules)->fails()) {
            throw new CatalogFailure;
        }
        $trailer = $data['trailer'];
        if ($trailer !== null) {
            if (Validator::make($trailer, ['name' => ['required', 'string', 'max:255'],
                'site' => ['required', 'in:YouTube'], 'key' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{11}$/D'],
                'type' => ['required', 'in:Trailer,Teaser']])->fails() || ! is_bool($trailer['official'] ?? null)) {
                throw new CatalogFailure;
            }
            $trailer = array_intersect_key($trailer, array_flip(['name', 'site', 'key', 'type', 'official']));
        }
        $result = ['tmdb_id' => $id, 'tagline' => $data['tagline'], 'trailer' => $trailer];
        foreach (['directors', 'cast', 'related'] as $field) {
            if (! array_is_list($data[$field])) {
                throw new CatalogFailure;
            }
            $result[$field] = [];
            foreach ($data[$field] as $row) {
                if (! is_array($row)) {
                    throw new CatalogFailure;
                }
                if ($field === 'related') {
                    $result[$field][] = $this->movie($row);

                    continue;
                }
                $personRules = ['name' => ['required', 'string', 'max:255']];
                if ($field === 'cast') {
                    $personRules += ['character' => ['present', 'nullable', 'string', 'max:255'],
                        'profile_path' => ['present', 'nullable', 'string', 'max:255', 'regex:~^/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+$~D']];
                }
                if (! is_int($row['tmdb_id'] ?? null) || $row['tmdb_id'] < 1 || $row['tmdb_id'] > 2147483647
                    || Validator::make($row, $personRules)->fails()) {
                    throw new CatalogFailure;
                }
                $result[$field][] = array_intersect_key($row, ['tmdb_id' => true] + $personRules);
            }
        }

        return ['data' => $result, 'meta' => ['stale' => $body['meta']['stale']]];
    }

    /** @param list<int> $tmdbIds Up to 50 IDs before deduplication; empty pages need no HTTP. */
    public function summaries(array $tmdbIds): array
    {
        $ids = $this->batchIds($tmdbIds);
        if ($ids === []) {
            return ['data' => [], 'meta' => ['requested_count' => 0, 'returned_count' => 0, 'missing_tmdb_ids' => []]];
        }

        $body = $this->request('summaries', ['tmdb_ids' => $ids], method: 'POST');
        $meta = $body['meta'] ?? null;
        if (! is_array($body['data'] ?? null) || ! array_is_list($body['data']) || ! is_array($meta)
            || ($meta['requested_count'] ?? null) !== count($ids)
            || ($meta['returned_count'] ?? null) !== count($body['data'])
            || ! is_array($meta['missing_tmdb_ids'] ?? null) || ! array_is_list($meta['missing_tmdb_ids'])
            || count($body['data']) + count($meta['missing_tmdb_ids']) !== count($ids)) {
            throw new CatalogFailure;
        }

        $requested = array_fill_keys($ids, true);
        $found = [];
        $missing = [];
        foreach ($body['data'] as $row) {
            if (! is_array($row)) {
                throw new CatalogFailure;
            }
            $movie = $this->movie($row);
            $id = $movie['tmdb_id'];
            if (! isset($requested[$id]) || isset($found[$id])) {
                throw new CatalogFailure;
            }
            $found[$id] = $movie;
        }
        foreach ($meta['missing_tmdb_ids'] as $id) {
            if (! is_int($id) || ! isset($requested[$id]) || isset($found[$id]) || isset($missing[$id])) {
                throw new CatalogFailure;
            }
            $missing[$id] = true;
        }

        // Restore caller order even if an upstream version returns the sets in a different order.
        $movies = [];
        $missingIds = [];
        foreach ($ids as $id) {
            if (isset($found[$id])) {
                $movies[] = $found[$id];
            } else {
                $missingIds[] = $id;
            }
        }

        return ['data' => $movies, 'meta' => [
            'requested_count' => count($ids), 'returned_count' => count($movies), 'missing_tmdb_ids' => $missingIds,
        ]];
    }

    /** @param list<int> $tmdbIds Up to 50 IDs. Returns genre lists or null, keyed by TMDB ID. */
    public function genres(array $tmdbIds): array
    {
        $ids = $this->batchIds($tmdbIds);
        if ($ids === []) {
            return [];
        }

        $rows = $this->request('genres', ['tmdb_ids' => $ids], method: 'POST')['data'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) !== count($ids)) {
            throw new CatalogFailure;
        }

        $requested = array_fill_keys($ids, true);
        $movies = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? ($row['tmdb_id'] ?? null) : null;
            if (! is_int($id) || ! isset($requested[$id]) || array_key_exists($id, $movies) || ! array_key_exists('genres', $row)) {
                throw new CatalogFailure;
            }

            $genres = $row['genres'];
            if ($genres === null) {
                $movies[$id] = null;

                continue;
            }
            if (! is_array($genres) || ! array_is_list($genres) || count($genres) > 32) {
                throw new CatalogFailure;
            }
            $movies[$id] = [];
            foreach ($genres as $genre) {
                if (! is_array($genre) || ! is_int($genre['id'] ?? null) || $genre['id'] < 1 || $genre['id'] > 2147483647
                    || ! is_string($genre['name'] ?? null) || trim($genre['name']) === '' || mb_strlen($genre['name']) > 255) {
                    throw new CatalogFailure;
                }
                $genreId = $genre['id'];
                $name = trim($genre['name']);
                if (! isset($movies[$id][$genreId]) || strcmp($name, $movies[$id][$genreId]) < 0) {
                    $movies[$id][$genreId] = $name;
                }
            }
        }

        return $movies;
    }

    private function batchIds(array $tmdbIds): array
    {
        if (! array_is_list($tmdbIds) || count($tmdbIds) > 50) {
            throw new InvalidArgumentException('Expected a list of at most 50 TMDB IDs.');
        }
        foreach ($tmdbIds as $id) {
            if (! is_int($id) || $id < 1 || $id > 2147483647) {
                throw new InvalidArgumentException('TMDB IDs must be integers between 1 and 2147483647.');
            }
        }

        return array_values(array_unique($tmdbIds));
    }

    public function managedMovies(array $params, ?int $id = null, bool $refresh = false): array
    {
        $body = $this->request('manage'.($id === null ? '' : '/'.$id).($refresh ? '/refresh' : ''), $params, method: $refresh ? 'POST' : 'GET');
        $rows = $id === null ? ($body['data'] ?? null) : [$body['data'] ?? null];
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) > 20) {
            throw new CatalogFailure;
        }
        $result = [];
        foreach ($rows as $row) {
            if (! is_array($row) || Validator::make($row, [
                'metadata_status' => ['required', 'in:fresh,stale,not_hydrated'],
                'metadata_fetched_at' => ['present', 'nullable', 'date'],
            ])->fails()) {
                throw new CatalogFailure;
            }
            $genres = $row['genres'] ?? null;
            $row['genres'] = $genres ?? [];
            $movie = $this->movie($row, true);
            if ($id !== null && $movie['tmdb_id'] !== $id) {
                throw new CatalogFailure;
            }
            $movie['genres'] = $genres === null ? null : $movie['genres'];
            $movie['metadata_status'] = $row['metadata_status'];
            $movie['metadata_fetched_at'] = $row['metadata_fetched_at'];
            $result[] = $movie;
        }
        if ($id !== null) {
            if ($refresh && (($body['meta']['outcome'] ?? null) !== 'refreshed'
                || $result[0]['metadata_status'] !== 'fresh' || $result[0]['metadata_fetched_at'] === null)) {
                throw new CatalogFailure;
            }

            return ['data' => $result[0]];
        }
        $meta = $body['meta'] ?? [];
        foreach (['page', 'total_pages', 'total_results'] as $field) {
            if (! is_int($meta[$field] ?? null) || $meta[$field] < 0) {
                throw new CatalogFailure;
            }
        }

        return ['data' => $result, 'meta' => array_intersect_key($meta, array_flip(['page', 'total_pages', 'total_results']))];
    }

    private function listing(string $operation, array $params): array
    {
        $body = $this->request($operation, $params);
        $meta = $body['meta'] ?? null;
        if (! is_array($body['data'] ?? null) || ! array_is_list($body['data']) || ! is_array($meta)
            || ($meta['page'] ?? null) !== $params['page']
            || ! is_int($meta['total_pages'] ?? null) || $meta['total_pages'] < 0 || $meta['total_pages'] > 500
            || ! is_int($meta['total_results'] ?? null) || $meta['total_results'] < 0) {
            throw new CatalogFailure;
        }
        $movies = [];
        foreach ($body['data'] as $movie) {
            if (! is_array($movie)) {
                throw new CatalogFailure;
            }
            $movies[] = $this->movie($movie);
        }

        return ['data' => $movies, 'meta' => array_intersect_key($meta, array_flip(['page', 'total_pages', 'total_results']))];
    }

    private function request(string $path, array $params, bool $detail = false, string $method = 'GET'): array
    {
        $refresh = $method === 'POST' && str_starts_with($path, 'manage/') && str_ends_with($path, '/refresh');
        $url = config('movie_catalog.url');
        $token = config('movie_catalog.token');
        if (! is_string($url) || ! filter_var($url, FILTER_VALIDATE_URL)
            || ! in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)
            || ! is_string($token) || trim($token) === '') {
            throw new CatalogFailure(refreshFailed: $refresh); // No request was dispatched.
        }
        try {
            $response = Http::acceptJson()->withHeaders(['X-VYBE-Service-Token' => $token])
                ->connectTimeout(config('movie_catalog.connect_timeout'))
                ->timeout(match ($path) {
                    'recommendation-candidates' => 25,
                    'contributor' => 24,
                    'summaries', 'genres' => config('movie_catalog.summary_timeout'),
                    default => config('movie_catalog.timeout'),
                })->withoutRedirecting()
                ->send($method, rtrim($url, '/').'/api/internal/v1/movies/'.$path, [
                    $method === 'POST' ? 'json' : 'query' => $params,
                ]);
        } catch (ConnectionException) {
            throw new CatalogFailure;
        }
        $body = $response->json();
        // These existing Catalog responses occur before the base metadata upsert:
        // lock/cooldown rejection, provider not-found, or provider/normalization
        // failure. Generic 5xx, lost replies and invalid success DTOs prove nothing.
        if ($refresh && ($response->status() === 409
            || ($response->status() === 404 && ($body['code'] ?? null) === 'MOVIE_NOT_FOUND')
            || ($response->status() === 503 && ($body['code'] ?? null) === 'UPSTREAM_UNAVAILABLE'))) {
            throw new CatalogFailure($response->status(), refreshFailed: true);
        }
        if (str_starts_with($path, 'manage/') && in_array($response->status(), [404, 409], true)) {
            throw new CatalogFailure($response->status());
        }
        if ($detail && $response->status() === 404 && ($body['code'] ?? null) === 'MOVIE_NOT_FOUND') {
            throw new CatalogFailure(404);
        }
        if ($method === 'GET' && $response->status() === 422 && is_array($body['errors'] ?? null)) {
            $errors = [];
            foreach (['page', 'query', 'tmdb_id', 'category', 'sort', 'genres', 'genre_match', 'year_from', 'year_to', 'rating_min', 'runtime_min', 'runtime_max', 'original_language'] as $field) {
                if (array_key_exists($field, $body['errors'])) {
                    $errors[$field] = ['The '.$field.' field is invalid.'];
                }
            }
            if ($errors !== []) {
                throw new CatalogFailure(422, $errors);
            }
        }
        if ($response->status() !== 200 || ! is_array($body)) {
            throw new CatalogFailure;
        }

        return $body;
    }

    private function movie(array $movie, bool $detail = false): array
    {
        $rules = [
            'tmdb_id' => ['required', 'integer', 'min:1', 'max:2147483647'],
            'title' => ['required', 'string', 'max:255'],
            'overview' => ['present', 'nullable', 'string'],
            'poster_path' => ['present', 'nullable', 'string', 'regex:~^/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+$~D'],
            'backdrop_path' => ['present', 'nullable', 'string', 'regex:~^/[a-zA-Z0-9_-]+\.[a-zA-Z0-9]+$~D'],
            'release_date' => ['present', 'nullable', 'date_format:Y-m-d'],
            'tmdb_rating' => ['present', 'nullable', 'numeric', 'between:0,10'],
            'tmdb_vote_count' => ['present', 'nullable', 'integer', 'min:0'],
        ];
        if ($detail) {
            $rules += [
                'original_title' => ['present', 'nullable', 'string'],
                'runtime' => ['present', 'nullable', 'integer', 'between:0,65535'],
                'original_language' => ['present', 'nullable', 'string', 'max:10'],
                'genres' => ['present', 'array'],
                'genres.*.id' => ['required', 'integer', 'min:1'],
                'genres.*.name' => ['required', 'string'],
            ];
        }
        if (Validator::make($movie, $rules)->fails() || ! is_int($movie['tmdb_id'] ?? null)
            || (isset($movie['tmdb_rating']) && ! is_int($movie['tmdb_rating']) && ! is_float($movie['tmdb_rating']))
            || (isset($movie['tmdb_vote_count']) && ! is_int($movie['tmdb_vote_count']))
            || ($detail && (isset($movie['runtime']) && ! is_int($movie['runtime']) || ! array_is_list($movie['genres'] ?? [])))) {
            throw new CatalogFailure;
        }
        $result = array_intersect_key($movie, array_filter($rules, fn ($key) => ! str_contains($key, '.'), ARRAY_FILTER_USE_KEY));
        if ($detail) {
            $result['genres'] = array_map(function (array $genre): array {
                if (! is_int($genre['id'])) {
                    throw new CatalogFailure;
                }

                return ['id' => $genre['id'], 'name' => $genre['name']];
            }, $movie['genres']);
        }

        return $result;
    }
}

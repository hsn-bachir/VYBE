<?php

namespace App\Services\MovieNights;

use App\Enums\MovieNightRsvp;
use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Models\MovieNight;
use App\Models\User;
use App\Services\AccountAccess;
use App\Services\Recommendations\PreferenceService;
use App\Services\Recommendations\RecommendationScorer;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

class GroupMovieMatch
{
    private const MIN_GROUP = 3;

    private const MAX_GROUP = 8;

    private const RATING_LIMIT = 5;

    private const SLATE_SIZE = 40;

    public function __construct(
        private MovieCatalogClient $catalog,
        private PreferenceService $preferences,
        private RecommendationScorer $scorer,
        private MovieNightRules $rules,
    ) {}

    public function consent(User $actor, int $id, ?bool $enabled = null): bool
    {
        return DB::transaction(function () use ($actor, $id, $enabled): bool {
            $night = $this->night($actor, $id, lock: $enabled !== null, write: $enabled === true, open: $enabled === true);
            $key = ['movie_night_id' => $night->id, 'user_id' => $actor->id];
            $consents = DB::table('movie_night_match_consents');
            if ($enabled === true) {
                $consents->insertOrIgnore($key + ['epoch' => (string) Str::uuid()]);
            } elseif ($enabled === false) {
                $consents->where($key)->delete();
            }

            return $consents->where($key)->exists();
        });
    }

    public function suggest(User $actor, int $id): array
    {
        $night = $this->night($actor, $id, write: true);
        $release = $night->match_release;
        // Cache only the summaries of the released IDs. Consent, ratings,
        // membership and shortlist decisions still come from PostgreSQL.
        $summaryKey = $release ? 'group-match:summaries:'.$night->id.':'.$release['fingerprint'] : null;
        $summaries = $summaryKey === null ? null : Cache::get($summaryKey);
        $sample = $this->sample($night);
        if ($sample === null || ($release && $release['fingerprint'] !== $sample['fingerprint'])) {
            return $this->general($actor, $id);
        }
        if ($release) {
            if ($summaries !== null) {
                return $this->response($night, $summaries, true);
            }
            $features = $this->catalog->recommendationCandidates(['reference_ids' => $release['ids']])['data'];
            $current = $this->night($actor, $id, write: true);
            if (($this->sample($current)['fingerprint'] ?? null) === $release['fingerprint']) {
                $movies = array_column(array_column($features, 'movie'), null, 'tmdb_id');
                $summaries = array_map(fn ($movieId) => $movies[$movieId] ?? null, $release['ids']);
                if (! in_array(null, $summaries, true)) {
                    Cache::put($summaryKey, $summaries, config('recommendations.ttl_seconds'));
                }

                return $this->response($current, $summaries, true);
            }

            return $this->general($actor, $id);
        }

        $references = array_values(array_unique(array_merge(...array_map('array_keys', $sample['signals']))));
        sort($references, SORT_NUMERIC);
        $features = $this->catalog->recommendationCandidates(['reference_ids' => $references])['data'];
        $profiles = array_map(fn ($signals) => $this->preferences->calculate(['signals' => $signals, 'watchlist' => []], $features)['genres'], $sample['signals']);
        $support = [];
        foreach ($profiles as $genres) {
            foreach ($genres as $genre => $strength) {
                if ($strength > 0) {
                    $support[$genre] = ($support[$genre] ?? 0) + 1;
                }
            }
        }
        $shared = array_keys(array_filter($support, fn ($count) => $count >= self::MIN_GROUP));
        usort($shared, fn ($a, $b) => [$support[$b], $a] <=> [$support[$a], $b]);
        if ($shared === []) {
            return $this->general($actor, $id);
        }

        $sources = array_map(fn ($genre) => ['kind' => 'genre', 'id' => $genre], array_slice($shared, 0, 3));
        $pool = $this->catalog->recommendationCandidates(['sources' => $sources]);
        if ($pool['meta']['partial']) {
            return $this->general($actor, $id);
        }
        $movies = $this->rank($pool['data'], $profiles, $shared, $sample['signals']);
        if ($movies === []) {
            return $this->general($actor, $id);
        }

        // Publish only one slate. Blindly reranking as people join, withdraw or edit
        // their ratings would let a host compare releases to isolate their tastes.
        $result = DB::transaction(function () use ($actor, $id, $movies, $sample): ?array {
            $night = $this->night($actor, $id, lock: true, write: true);
            if (($this->sample($night)['fingerprint'] ?? null) !== $sample['fingerprint']) {
                return null;
            }
            $release = ['fingerprint' => $sample['fingerprint'], 'ids' => array_column($movies, 'tmdb_id')];
            if ($night->match_release === null) {
                MovieNight::withoutTimestamps(fn () => $night->forceFill(['match_release' => $release])->save());
            }

            return $night->match_release === $release ? $this->response($night, $movies, true) : null;
        });

        return $result ?? $this->general($actor, $id);
    }

    private function night(User $actor, int $id, bool $lock = false, bool $write = false, bool $open = true): MovieNight
    {
        $actor = $lock ? AccountAccess::lock($actor, community: $write) : ($actor->fresh() ?? abort(404));
        abort_unless(Gate::forUser($actor)->allows('viewAny', MovieNight::class), 404);
        // The scoped fetch checks visibility through the same policy predicate.
        $query = MovieNight::query()->visibleTo($actor)->whereKey($id);
        $night = ($lock ? $query->lockForUpdate() : $query)->firstOrFail();
        if ($open) {
            $this->rules->assertOpen($night);
        }
        if ($write) {
            Gate::forUser($actor)->authorize('nominate', $night);
        }

        return $night;
    }

    private function sample(MovieNight $night): ?array
    {
        $consents = DB::table('movie_night_match_consents as consent')
            ->join('users', 'users.id', '=', 'consent.user_id')
            ->where('consent.movie_night_id', $night->id)
            ->where('users.account_status', User::STATUS_ACTIVE)->whereNotNull('users.email_verified_at')
            ->where('users.invitation_pending', false)
            ->where(fn (Builder $query) => $query->where('consent.user_id', $night->host_user_id)
                ->orWhereExists(fn (Builder $rsvp) => $rsvp->selectRaw('1')->from('movie_night_invitations')
                    ->where('movie_night_id', $night->id)->whereColumn('invited_user_id', 'consent.user_id')
                    ->where('rsvp_status', MovieNightRsvp::Accepted->value)))
            ->orderBy('consent.user_id')->limit(self::MAX_GROUP + 1)->pluck('consent.epoch', 'consent.user_id')->all();
        if (count($consents) < self::MIN_GROUP || count($consents) > self::MAX_GROUP) {
            return null;
        }

        // Each indexed user's recent sample is limited before SQL combines the rows.
        $queries = [];
        foreach (array_keys($consents) as $userId) {
            $recent = DB::table('movie_ratings')->where('user_id', $userId)
                ->orderByDesc('updated_at')->orderByDesc('id')->limit(self::RATING_LIMIT)
                ->select('user_id', 'tmdb_id', 'rating');
            $queries[] = DB::query()->fromSub($recent, 'recent')->select('user_id', 'tmdb_id', 'rating');
        }
        $ratings = array_shift($queries);
        foreach ($queries as $query) {
            $ratings->unionAll($query);
        }
        $signals = [];
        foreach (DB::query()->fromSub($ratings, 'sample')->orderBy('user_id')->orderBy('tmdb_id')->get() as $rating) {
            $signals[$rating->user_id][$rating->tmdb_id] = [1 => -1, 2 => -.6, 3 => 0, 4 => .75, 5 => 1][$rating->rating];
        }
        if (count($signals) < self::MIN_GROUP) {
            return null;
        }

        return ['signals' => $signals, 'fingerprint' => hash_hmac('sha256', json_encode([$consents, $signals], JSON_THROW_ON_ERROR), config('app.key'))];
    }

    private function rank(array $pool, array $profiles, array $shared, array $signals): array
    {
        $ranked = [];
        foreach ($pool as $candidate) {
            $movie = $candidate['movie'];
            if (empty($movie['poster_path'])) {
                continue;
            }
            $id = $movie['tmdb_id'];
            $genres = array_values(array_intersect(array_column($candidate['genres'], 'id'), $shared));
            $affinity = [];
            foreach ($profiles as $profile) {
                $values = array_intersect_key($profile, array_fill_keys($genres, true));
                $affinity[] = $genres ? array_sum($values) / count($genres) : 0;
            }
            $group = count($affinity);
            $seen = count(array_filter($signals, fn ($sample) => array_key_exists($id, $sample)));
            $quality = $this->scorer->score($candidate, ['genres' => [], 'actors' => [], 'writers' => [], 'directors' => [], 'loved' => [], 'watchlist' => []])['components']['Q'];
            $score = .50 * array_sum($affinity) / $group
                + .20 * count(array_filter($affinity, fn ($value) => $value > 0)) / $group
                + .30 * $quality - .10 * $seen / $group;
            $ranked[$id] = ['movie' => $movie, 'score' => $score, 'genre' => $genres[0] ?? ($candidate['genres'][0]['id'] ?? null)];
        }
        uasort($ranked, fn ($a, $b) => [$b['score'], $a['movie']['tmdb_id']] <=> [$a['score'], $b['movie']['tmdb_id']]);
        $movies = [];
        $genres = [];
        while ($ranked && count($movies) < self::SLATE_SIZE) {
            $best = null;
            $score = -INF;
            foreach ($ranked as $id => $candidate) {
                $adjusted = $candidate['score'] - min(.16, .04 * ($genres[$candidate['genre']] ?? 0));
                if ($adjusted > $score) {
                    $best = $id;
                    $score = $adjusted;
                }
            }
            $next = $ranked[$best];
            $movies[] = $next['movie'];
            $genres[$next['genre']] = ($genres[$next['genre']] ?? 0) + 1;
            unset($ranked[$best]);
        }

        return $movies;
    }

    private function general(User $actor, int $id): array
    {
        $movies = $this->catalog->popular(1)['data'];
        $result = $this->response($this->night($actor, $id, write: true), $movies, false);
        if (count($result['data']) < 10 && count($movies) >= 20) {
            $movies = [...$movies, ...$this->catalog->popular(2)['data']];
            $result = $this->response($this->night($actor, $id, write: true), $movies, false);
        }

        return $result;
    }

    private function response(MovieNight $night, array $movies, bool $personalized): array
    {
        $shortlist = array_fill_keys($night->movies()->pluck('tmdb_id')->all(), true);
        $eligible = [];
        foreach ($movies as $movie) {
            if (isset($movie['tmdb_id']) && ! empty($movie['poster_path']) && ! isset($shortlist[$movie['tmdb_id']])) {
                $eligible[$movie['tmdb_id']] = $movie;
            }
        }

        return ['data' => array_slice(array_values($eligible), 0, 10),
            'meta' => ['mode' => $personalized ? 'group' : 'general',
                'explanation' => $personalized
                    ? 'These picks balance shared genre interests, movie quality, and variety.'
                    : 'These are popular movies from general discovery.']];
    }
}

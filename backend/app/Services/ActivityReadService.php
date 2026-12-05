<?php

namespace App\Services;

use App\Integrations\MovieCatalog\CatalogFailure;
use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Models\User;
use App\Support\ActivityCursor;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ActivityReadService
{
    public function __construct(private MovieCatalogClient $catalog) {}

    public function following(User $viewer, int $perPage, ?string $boundary, ?string $kind = null): array
    {
        return $this->page($viewer, null, $perPage, $boundary, $kind);
    }

    public function profile(int $subject, int $perPage, ?string $boundary, ?string $kind = null): array
    {
        return $this->page(null, $subject, $perPage, $boundary, $kind);
    }

    public function everyone(int $perPage, ?string $boundary, ?string $kind = null): array
    {
        return $this->page(null, null, $perPage, $boundary, $kind);
    }

    private function authorize(?User $viewer, ?int $subject): void
    {
        if ($subject !== null) {
            app(ProfileService::class)->publicProfile($subject);

            return;
        }
        if ($viewer === null) {
            return;
        }
        $current = User::query()->find($viewer->id);
        abort_unless($current, 401, 'Unauthenticated.');
        if (! $current->canAccessAccount()) {
            throw new HttpResponseException(response()->json([
                'message' => 'This account cannot access VYBE.',
                'code' => $current->account_status === User::STATUS_BANNED ? 'ACCOUNT_BANNED' : 'ACCOUNT_DEACTIVATED',
            ], 403)->header('Cache-Control', 'no-store, private'));
        }
        abort_unless($current->hasVerifiedEmail() && ! $current->invitation_pending, 403, 'Your account is not verified.');
    }

    private function eligible(?int $viewer, ?int $subject, ?string $kind = null): Builder
    {
        $query = DB::table('social_activities as a')->join('users as actor', 'actor.id', '=', 'a.user_id')
            ->join('user_activity_settings as settings', 'settings.user_id', '=', 'actor.id')
            ->leftJoin('reviews as review', function (JoinClause $join): void {
                $join->on('review.id', '=', 'a.source_id')->on('review.user_id', '=', 'a.user_id')
                    ->where('a.kind', 'review')->where('review.visibility', 'visible');
            })->leftJoin('movie_ratings as rating', function (JoinClause $join): void {
                $join->on('rating.id', '=', 'a.source_id')->on('rating.user_id', '=', 'a.user_id')
                    ->where('a.kind', 'rating')->whereBetween('rating.rating', [1, 5]);
            })->leftJoin('collections as collection', function (JoinClause $join): void {
                $join->on('collection.id', '=', 'a.source_id')->on('collection.user_id', '=', 'a.user_id')
                    ->where('a.kind', 'collection')->where('collection.visibility', 'public')->whereNull('collection.system_key');
            })->whereIn('actor.account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
            ->whereNotNull('actor.email_verified_at')->where('actor.invitation_pending', false)
            ->where(function (Builder $query): void {
                $query->where(fn (Builder $q) => $q->where('a.kind', 'review')->where('settings.share_reviews', true)->whereNotNull('review.id'))
                    ->orWhere(fn (Builder $q) => $q->where('a.kind', 'rating')->where('settings.share_ratings', true)->whereNotNull('rating.id'))
                    ->orWhere(fn (Builder $q) => $q->where('a.kind', 'collection')->where('settings.share_collections', true)->whereNotNull('collection.id'));
            });
        if ($kind !== null) {
            $query->where('a.kind', $kind);
        }
        if ($subject !== null) {
            return $query->where('a.user_id', $subject);
        }
        if ($viewer === null) {
            return $query;
        }

        return $query->where('a.user_id', '<>', $viewer)->whereExists(function (Builder $follow) use ($viewer): void {
            $follow->selectRaw('1')->from('user_follows')->where('follower_id', $viewer)->whereColumn('followed_id', 'a.user_id');
        });
    }

    private function projections(Builder $query): Builder
    {
        return $query->select(['a.id', 'a.kind', 'a.occurred_at', 'actor.id as actor_id', 'actor.username', 'actor.avatar_url',
            'review.id as review_id', 'review.tmdb_id as review_movie', 'review.body', 'review.contains_spoilers', 'review.moderator_spoiler',
            'review.created_at as review_created_at', 'review.updated_at as review_updated_at',
            'rating.tmdb_id as rating_movie', 'rating.rating', 'collection.id as collection_id', 'collection.name', 'collection.description'])
            ->selectSub(DB::table('collection_movies')->selectRaw('COUNT(*)')->whereColumn('collection_id', 'collection.id'), 'movie_count');
    }

    private function previews(Collection $rows, ?int $viewer, ?int $subject, ?string $kind): Collection
    {
        $ids = $rows->where('kind', 'collection')->pluck('id')->all();
        if ($ids === []) {
            return collect();
        }
        $eligible = $this->eligible($viewer, $subject, $kind)->whereIn('a.id', $ids)->where('a.kind', 'collection')->select('a.source_id');
        $ranked = DB::table('collection_movies as movie')->joinSub($eligible, 'eligible', 'eligible.source_id', '=', 'movie.collection_id')
            ->select(['movie.collection_id', 'movie.tmdb_id'])
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY movie.collection_id ORDER BY movie.created_at DESC, movie.id DESC) AS position');

        return DB::query()->fromSub($ranked, 'previews')->where('position', '<=', 3)->orderBy('position')->get()->groupBy('collection_id');
    }

    private function page(?User $viewer, ?int $subject, int $perPage, ?string $boundary, ?string $kind): array
    {
        // HTTP handlers call this without a transaction; never keep a snapshot/lock across Catalog I/O.
        $this->authorize($viewer, $subject);
        $query = $this->projections($this->eligible($viewer?->id, $subject, $kind));
        // All signed-engine IDs are below an unsigned-only boundary; do not bind an overflowing bigint there.
        if ($boundary !== null && (! ActivityCursor::beyondSignedRange($boundary) || DB::getDriverName() === 'mysql')) {
            $query->where('a.id', '<', $boundary);
        }
        $scanned = $query->orderByDesc('a.id')->limit($perPage + 1)->get();
        $candidates = $scanned->take($perPage);
        $next = $scanned->count() > $perPage
            ? ActivityCursor::encode((string) $candidates->last()->id, $viewer === null && $subject === null)
            : null;
        $previews = $this->previews($candidates, $viewer?->id, $subject, $kind);
        $movieIds = $candidates->flatMap(fn ($row) => match ($row->kind) {
            'review' => [(int) $row->review_movie], 'rating' => [(int) $row->rating_movie],
            'collection' => $previews->get($row->collection_id, collect())->pluck('tmdb_id')->map(fn ($id) => (int) $id)->all(),
        })->unique()->values()->all();
        $metadata = [];
        $unavailable = false;
        foreach (array_chunk($movieIds, 50) as $chunk) {
            try {
                $movies = array_column($this->catalog->summaries($chunk)['data'], null, 'tmdb_id');
                foreach ($chunk as $id) {
                    $metadata[$id] = ['movie' => $movies[$id] ?? null, 'status' => isset($movies[$id]) ? 'available' : 'missing'];
                }
            } catch (CatalogFailure) {
                $unavailable = true;
                foreach ($chunk as $id) {
                    $metadata[$id] = ['movie' => null, 'status' => 'unavailable'];
                }
            }
        }
        // Fresh statements after all provider calls, including empty/missing/outage paths.
        $this->authorize($viewer, $subject);
        $current = $candidates->isEmpty() ? collect() : $this->projections($this->eligible($viewer?->id, $subject, $kind))
            ->whereIn('a.id', $candidates->pluck('id')->all())->orderByDesc('a.id')->get();
        $currentPreviews = $this->previews($current, $viewer?->id, $subject, $kind);

        return ['entries' => $current->map(fn ($row) => ['row' => $row, 'metadata' => $metadata,
            'previews' => $currentPreviews->get($row->collection_id, collect())]),
            'meta' => ['per_page' => $perPage, 'next_cursor' => $next, 'metadata_unavailable' => $unavailable]];
    }
}

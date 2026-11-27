<?php

namespace App\Services;

use App\Exceptions\ReviewExists;
use App\Models\Review;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

class ReviewService
{
    public function __construct(private LibraryMetadata $metadata, private ActivityService $activities) {}

    public function listing(int $movie, int $page, int $perPage): array
    {
        $rows = Review::query()->where('tmdb_id', $movie)->where('visibility', 'visible')->with('user:id,username,avatar_url')
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        return ['entries' => $rows->getCollection(), 'meta' => ['page' => $rows->currentPage(), 'per_page' => $rows->perPage(),
            'total_pages' => (int) ceil($rows->total() / $rows->perPage()), 'total_results' => $rows->total()]];
    }

    public function own(User $user, int $movie): ?Review
    {
        return $user->reviews()->where('tmdb_id', $movie)->with('user:id,username,avatar_url')->first();
    }

    private function publicReviews(int $subject): Builder
    {
        return Review::query()->where('user_id', $subject)->where('visibility', 'visible')
            ->whereHas('user', fn (Builder $query) => $query->whereIn('account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
                ->whereNotNull('email_verified_at')->where('invitation_pending', false));
    }

    public function publicListing(int $subject, int $page, int $perPage): array
    {
        app(ProfileService::class)->publicProfile($subject);
        $rows = $this->publicReviews($subject)->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);
        $ids = $rows->getCollection()->map(fn (Review $review) => (string) $review->getRawOriginal('id'))->all();
        // Existing cache-only summary batching sends movie IDs only, and performs no transaction/locking.
        $enriched = $this->metadata->enrich($rows);
        $movies = $rows->getCollection()->keyBy(fn (Review $review) => (string) $review->getRawOriginal('id'))->map(fn (Review $review) => [
            'tmdb_id' => $review->tmdb_id, 'movie' => $review->getAttribute('movie'), 'status' => $review->getAttribute('metadata_status'),
        ]);
        $author = app(ProfileService::class)->publicProfile($subject);
        $current = $ids === [] ? collect() : $this->publicReviews($subject)->whereIn('id', $ids)
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        foreach ($current as $review) {
            $candidate = $movies->get((string) $review->getRawOriginal('id'));
            $metadata = $candidate && $candidate['tmdb_id'] === $review->tmdb_id ? $candidate : ['movie' => null, 'status' => 'missing'];
            $review->setRelation('user', $author);
            $review->setAttribute('movie', $metadata['movie']);
            $review->setAttribute('metadata_status', $metadata['status']);
        }
        // Totals are public-source filtered again after I/O; no refill or stale hidden-review count.
        $total = $this->publicReviews($subject)->count();

        return ['entries' => $current, 'meta' => ['page' => $page, 'per_page' => $perPage,
            'total_pages' => (int) ceil($total / $perPage), 'total_results' => $total,
            'metadata_unavailable' => $enriched['meta']['metadata_unavailable']]];
    }

    public function create(User $user, int $movie, array $values): Review
    {
        if ($user->reviews()->where('tmdb_id', $movie)->exists()) {
            throw new ReviewExists;
        }
        $this->metadata->confirm($movie);
        try {
            return DB::transaction(function () use ($user, $movie, $values): Review {
                $current = AccountAccess::lock($user, true);
                $review = $user->reviews()->create(['tmdb_id' => $movie] + $values + ['contains_spoilers' => false]);
                $this->activities->record($current, $review);

                return $review->load('user:id,username,avatar_url');
            }, 3);
        } catch (UniqueConstraintViolationException) {
            throw new ReviewExists;
        }
    }

    public function update(User $user, int $movie, int $id, array $values): Review
    {
        return DB::transaction(function () use ($user, $movie, $id, $values): Review {
            AccountAccess::lock($user, true);
            $review = $user->reviews()->where('tmdb_id', $movie)->whereKey($id)->lockForUpdate()->firstOrFail();
            $review->fill($values)->save();

            return $review->load('user:id,username,avatar_url');
        }, 3);
    }

    public function delete(User $user, int $movie, int $id): void
    {
        DB::transaction(function () use ($user, $movie, $id): void {
            $current = AccountAccess::lock($user);
            $review = $user->reviews()->where('tmdb_id', $movie)->whereKey($id)->lockForUpdate()->firstOrFail();
            $this->activities->remove($current, $review);
            $review->delete();
        }, 3);
    }
}

<?php

namespace App\Services;

use App\Integrations\MovieCatalog\CatalogFailure;
use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Models\Collection;
use App\Models\CollectionMovie;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CollectionService
{
    public function __construct(private LibraryMetadata $metadata, private MovieCatalogClient $catalog, private ActivityService $activities) {}

    public function owned(User $user, int $id): Collection
    {
        return $user->collections()->whereKey($id)->first() ?? abort(404, 'Not found.');
    }

    public function listing(User $user, int $page, int $perPage, ?int $movie, bool $includePreviews = true): array
    {
        $query = $user->collections()->withCount('movies');
        if ($includePreviews) {
            $query->with(['movies' => fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id')->limit(3)]);
        }
        if ($movie !== null) {
            $query->withExists(['movies as contains_movie' => fn ($q) => $q->where('tmdb_id', $movie)]);
        }
        $rows = $query->orderByRaw("CASE WHEN system_key = 'favorites' THEN 0 ELSE 1 END")
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        return $this->collectionPage($rows, $includePreviews);
    }

    public function discoverPublic(int $page, int $perPage): array
    {
        $rows = $this->publicQuery()
            ->with(['movies' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id')->limit(3)])
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        return $this->publicPage($rows);
    }

    public function publicListing(int $userId, int $page, int $perPage): array
    {
        // Reuse M4.1 eligibility and its indistinguishable unavailable response.
        app(ProfileService::class)->publicProfile($userId);
        $rows = $this->publicQuery()->where('user_id', $userId)
            ->with(['movies' => fn ($query) => $query->orderByDesc('created_at')->orderByDesc('id')->limit(3)])
            ->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage, ['*'], 'page', $page);

        return $this->publicPage($rows, $userId);
    }

    public function publicCollection(int $id): Collection
    {
        return $this->publicQuery()->whereKey($id)->first() ?? abort(404, 'Not found.');
    }

    public function publicMovies(int $id, int $page, int $perPage): array
    {
        $rows = $this->publicCollection($id)->movies()->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        $enriched = $this->metadata->enrich($rows);
        // No transaction/snapshot crosses Catalog I/O. Reauthorize the collection and
        // retain only original membership IDs still belonging to that public source.
        $collection = $this->publicCollection($id);
        $candidates = $rows->getCollection()->keyBy('id');
        $current = $candidates->isEmpty() ? collect() : $collection->movies()->whereIn('id', $candidates->keys())
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        foreach ($current as $entry) {
            $candidate = $candidates->get($entry->id);
            $sameMovie = $candidate->tmdb_id === $entry->tmdb_id;
            $entry->setAttribute('movie', $sameMovie ? $candidate->getAttribute('movie') : null);
            $entry->setAttribute('metadata_status', $sameMovie ? $candidate->getAttribute('metadata_status') : 'missing');
        }
        $total = (int) $collection->movies_count;

        return ['entries' => $current, 'meta' => array_replace($enriched['meta'], [
            'total_results' => $total, 'total_pages' => (int) ceil($total / $perPage),
        ])];
    }

    private function publicQuery(): Builder
    {
        return Collection::query()->where('visibility', Collection::PUBLIC)->whereNull('system_key')
            ->whereHas('user', fn ($query) => $query->whereIn('account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
                ->whereNotNull('email_verified_at')->where('invitation_pending', false))
            ->with('user:id,username,avatar_url')->withCount('movies');
    }

    private function publicPage(LengthAwarePaginator $rows, ?int $subject = null): array
    {
        $ids = $rows->getCollection()->pluck('id')->all();
        $enriched = $this->collectionPage($rows, true);
        $metadata = $rows->getCollection()->flatMap(fn (Collection $collection) => $collection->preview_movies)
            ->keyBy('tmdb_id');
        if ($subject !== null) {
            app(ProfileService::class)->publicProfile($subject);
        }
        $query = $this->publicQuery()->when($subject !== null, fn (Builder $q) => $q->where('user_id', $subject));
        $current = $ids === [] ? collect() : (clone $query)->whereIn('id', $ids)
            ->with(['movies' => fn ($q) => $q->orderByDesc('created_at')->orderByDesc('id')->limit(3)])
            ->orderByDesc('created_at')->orderByDesc('id')->get();
        foreach ($current as $collection) {
            $collection->setAttribute('preview_movies', $collection->movies->map(fn ($entry) => [
                'tmdb_id' => $entry->tmdb_id, 'title' => $metadata->get($entry->tmdb_id)['title'] ?? null,
                'poster_path' => $metadata->get($entry->tmdb_id)['poster_path'] ?? null,
            ])->all());
            $collection->unsetRelation('movies');
        }
        $total = $query->count();

        return ['entries' => $current, 'meta' => array_replace($enriched['meta'], [
            'total_results' => $total, 'total_pages' => (int) ceil($total / $rows->perPage()),
        ])];
    }

    private function collectionPage(LengthAwarePaginator $rows, bool $includePreviews): array
    {
        $ids = $includePreviews ? $rows->getCollection()->flatMap(fn (Collection $collection) => $collection->movies->pluck('tmdb_id'))
            ->unique()->values()->all() : [];
        $summaries = [];
        $unavailable = false;
        foreach (array_chunk($ids, 50) as $chunk) {
            try {
                foreach ($this->catalog->summaries($chunk)['data'] as $movieRow) {
                    $summaries[$movieRow['tmdb_id']] = $movieRow;
                }
            } catch (CatalogFailure) {
                $unavailable = true;
            }
        }
        foreach ($rows as $collection) {
            $collection->setAttribute('preview_movies', $includePreviews ? $collection->movies->map(fn ($entry) => [
                'tmdb_id' => $entry->tmdb_id,
                'title' => $summaries[$entry->tmdb_id]['title'] ?? null,
                'poster_path' => $summaries[$entry->tmdb_id]['poster_path'] ?? null,
            ])->all() : []);
            if ($includePreviews) {
                $collection->unsetRelation('movies');
            }
        }

        return ['entries' => $rows->getCollection(), 'meta' => ['page' => $rows->currentPage(), 'per_page' => $rows->perPage(),
            'total_pages' => (int) ceil($rows->total() / $rows->perPage()), 'total_results' => $rows->total(),
            'preview_metadata_unavailable' => $unavailable]];
    }

    public function create(User $user, array $values): Collection
    {
        $this->guardReservedName($values);

        return DB::transaction(function () use ($user, $values): Collection {
            $current = AccountAccess::lock($user);
            if (($values['visibility'] ?? Collection::PRIVATE) === Collection::PUBLIC) {
                $this->guardPublicContribution($current);
            }

            $collection = $user->collections()->create($values);
            if ($collection->visibility === Collection::PUBLIC) {
                $this->activities->record($current, $collection);
            }

            return $collection->loadCount('movies');
        }, 3);
    }

    public function update(User $user, int $id, array $values): Collection
    {
        $this->guardReservedName($values);

        return DB::transaction(function () use ($user, $id, $values) {
            $current = AccountAccess::lock($user);
            $collection = $user->collections()->whereKey($id)->lockForUpdate()->first() ?? abort(404, 'Not found.');
            abort_if($collection->system_key !== null, 403, 'Built-in collections cannot be edited.');
            if (($values['visibility'] ?? null) === Collection::PUBLIC
                || ($collection->visibility === Collection::PUBLIC && array_intersect_key($values, array_flip(['name', 'description'])) !== [])) {
                $this->guardPublicContribution($current);
            }
            $previousVisibility = $collection->visibility;
            $collection->update($values);
            if ($previousVisibility !== $collection->visibility) {
                if ($collection->visibility === Collection::PUBLIC) {
                    $this->activities->record($current, $collection);
                } else {
                    $this->activities->remove($current, $collection);
                }
            }

            return $collection->loadCount('movies');
        }, 3);
    }

    public function delete(User $user, int $id): void
    {
        DB::transaction(function () use ($user, $id): void {
            $current = AccountAccess::lock($user);
            $collection = $user->collections()->whereKey($id)->lockForUpdate()->first() ?? abort(404, 'Not found.');
            abort_if($collection->system_key !== null, 403, 'Built-in collections cannot be deleted.');
            $this->activities->remove($current, $collection);
            $collection->delete();
        }, 3);
    }

    public function movies(User $user, int $id, int $page, int $perPage): array
    {
        $rows = $this->owned($user, $id)->movies()->orderByDesc('created_at')->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return $this->metadata->enrich($rows);
    }

    public function add(User $user, int $id, int $movie): CollectionMovie
    {
        $collection = $this->owned($user, $id);
        if ($collection->visibility === Collection::PUBLIC) {
            $this->guardPublicContribution($user->fresh());
        }
        if ($entry = $collection->movies()->where('tmdb_id', $movie)->first()) {
            return $entry;
        }
        // Network I/O happens before locking; re-resolve ownership after it completes.
        $this->metadata->confirm($movie);

        return DB::transaction(function () use ($user, $id, $movie) {
            $current = AccountAccess::lock($user);
            $collection = $user->collections()->whereKey($id)->lockForUpdate()->first() ?? abort(404, 'Not found.');
            if ($collection->visibility === Collection::PUBLIC) {
                $this->guardPublicContribution($current);
            }

            // Parent lock serializes against deletion. Unique membership key remains the final authority.
            return $collection->movies()->firstOrCreate(['tmdb_id' => $movie]);
        }, 3);
    }

    public function remove(User $user, int $id, int $movie): void
    {
        DB::transaction(function () use ($user, $id, $movie) {
            AccountAccess::lock($user);
            $collection = $user->collections()->whereKey($id)->lockForUpdate()->first() ?? abort(404, 'Not found.');
            $collection->movies()->where('tmdb_id', $movie)->delete();
        }, 3);
    }

    private function guardReservedName(array $values): void
    {
        if (isset($values['name']) && mb_strtolower(trim($values['name'])) === 'favorites') {
            throw ValidationException::withMessages(['name' => ['Favorites is reserved for your built-in collection.']]);
        }
    }

    private function guardPublicContribution(?User $user): void
    {
        abort_unless($user && $user->canWriteCommunity() && $user->hasVerifiedEmail() && ! $user->invitation_pending,
            403, 'This account cannot publish or expand public collections.');
    }
}

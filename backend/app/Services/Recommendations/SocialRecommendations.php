<?php

namespace App\Services\Recommendations;

use App\Integrations\MovieCatalog\CatalogFailure;
use App\Integrations\MovieCatalog\MovieCatalogClient;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SocialRecommendations
{
    public function __construct(private MovieCatalogClient $catalog) {}

    public function feed(User $viewer): array
    {
        $since = now('UTC')->subDays(30);
        $ids = $this->ranked($viewer, $since)->limit(36)->pluck('watched.tmdb_id')->map(fn ($id) => (int) $id)->all();
        if ($ids === []) {
            return ['data' => [], 'meta' => ['metadata_unavailable' => false]];
        }

        try {
            $movies = array_column($this->catalog->summaries($ids)['data'], null, 'tmdb_id');
        } catch (CatalogFailure) {
            return ['data' => [], 'meta' => ['metadata_unavailable' => true]];
        }
        if ($movies === []) {
            return ['data' => [], 'meta' => ['metadata_unavailable' => false]];
        }

        // Catalog enrichment can outlive consent, a follow or the viewer's exclusion state.
        $rows = $this->ranked($viewer, $since)->whereIn('watched.tmdb_id', array_keys($movies))->limit(12)->get();

        return ['data' => $rows->map(fn ($row) => [
            'movie' => $movies[$row->tmdb_id],
            'watched_by' => (int) $row->watched_by,
        ])->all(), 'meta' => ['metadata_unavailable' => false]];
    }

    private function ranked(User $viewer, CarbonInterface $since): Builder
    {
        return DB::table('user_follows as follows')
            ->join('watched_movies as watched', 'watched.user_id', '=', 'follows.followed_id')
            ->join('user_activity_settings as setting', 'setting.user_id', '=', 'watched.user_id')
            ->join('users as actor', 'actor.id', '=', 'watched.user_id')
            ->join('users as viewer', 'viewer.id', '=', 'follows.follower_id')
            ->where('follows.follower_id', $viewer->id)
            ->whereIn('viewer.account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
            ->whereNotNull('viewer.email_verified_at')->where('viewer.invitation_pending', false)
            ->where('viewer.password_session_version', $viewer->password_session_version)
            ->where('actor.account_status', User::STATUS_ACTIVE)
            ->whereNotNull('actor.email_verified_at')->where('actor.invitation_pending', false)
            ->whereColumn('watched.id', '>', 'setting.share_watched_after_id')
            ->where('watched.watched_at', '>=', $since)
            ->whereNotExists(fn (Builder $query) => $query->selectRaw('1')->from('watched_movies as own')
                ->where('own.user_id', $viewer->id)->whereColumn('own.tmdb_id', 'watched.tmdb_id'))
            ->select('watched.tmdb_id')
            ->selectRaw('count(distinct watched.user_id) as watched_by, max(watched.watched_at) as recently_watched')
            ->groupBy('watched.tmdb_id')
            ->orderByDesc('watched_by')->orderByDesc('recently_watched')->orderBy('watched.tmdb_id');
    }
}

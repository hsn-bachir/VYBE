<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserFollow;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class FollowService
{
    public function discover(User $actor, ?string $prefix, int $page, int $perPage): array
    {
        $current = User::query()->find($actor->id);
        abort_unless($current, 401, 'Unauthenticated.');
        if (! $current->canAccessAccount()) {
            throw new HttpResponseException(response()->json(['message' => 'This account cannot access VYBE.',
                'code' => $current->account_status === User::STATUS_BANNED ? 'ACCOUNT_BANNED' : 'ACCOUNT_DEACTIVATED'], 403)
                ->header('Cache-Control', 'no-store, private'));
        }
        $this->verifiedActor($current);
        $query = $this->eligibleUsers()->whereKeyNot($current->id)->where('users.id', '<=', 2147483647)
            ->select(['users.id', 'users.username', 'users.avatar_url'])
            ->selectRaw('EXISTS (SELECT 1 FROM user_follows WHERE follower_id = ? AND followed_id = users.id) AS is_following', [$current->id]);
        if ($prefix !== null) {
            $query->whereRaw("users.username LIKE ? ESCAPE '!'", [str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $prefix).'%']);
        }
        $rows = $query->orderByDesc('users.id')->paginate($perPage, ['*'], 'page', $page);
        foreach ($rows as $member) {
            $member->setAttribute('relationship', $this->state($current, (int) $member->id, (bool) $member->is_following));
        }

        return ['entries' => $rows->getCollection(), 'meta' => ['page' => $page, 'per_page' => $perPage,
            'total_pages' => (int) ceil($rows->total() / $perPage), 'total_results' => $rows->total()]];
    }

    private function eligibleUsers(): Builder
    {
        return User::query()->whereIn('users.account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
            ->whereNotNull('users.email_verified_at')->where('users.invitation_pending', false);
    }

    private function subject(int $id): void
    {
        abort_unless($this->eligibleUsers()->whereKey($id)->exists(), 404, 'Not found.');
    }

    private function members(int $id, bool $followers): Builder
    {
        $counterpart = $followers ? 'follower_id' : 'followed_id';
        $subject = $followers ? 'followed_id' : 'follower_id';

        return $this->eligibleUsers()->join('user_follows', 'users.id', '=', 'user_follows.'.$counterpart)
            ->where('user_follows.'.$subject, $id);
    }

    public function counts(int $id): array
    {
        $this->subject($id);

        return ['followers_count' => $this->members($id, true)->count(),
            'following_count' => $this->members($id, false)->count()];
    }

    public function listing(int $id, bool $followers, int $page, int $perPage): array
    {
        $this->subject($id);
        $rows = $this->members($id, $followers)->select(['users.id', 'users.username', 'users.avatar_url'])
            ->orderByDesc('user_follows.created_at')->orderByDesc('user_follows.id')
            ->paginate($perPage, ['*'], 'page', $page);

        return ['entries' => $rows->getCollection(), 'meta' => ['page' => $rows->currentPage(), 'per_page' => $rows->perPage(),
            'total_pages' => (int) ceil($rows->total() / $rows->perPage()), 'total_results' => $rows->total()]];
    }

    private function verifiedActor(User $actor): void
    {
        abort_unless($actor->hasVerifiedEmail() && ! $actor->invitation_pending, 403, 'Your account is not verified.');
    }

    private function state(User $actor, int $id, bool $following): array
    {
        return ['target_id' => $id, 'is_following' => $following,
            'can_follow' => $id !== (int) $actor->id && ! $following && $actor->canWriteCommunity(),
            'can_unfollow' => $id !== (int) $actor->id && $following];
    }

    public function relationship(User $actor, int $id): array
    {
        $this->verifiedActor($actor);
        $this->subject($id);

        return $this->state($actor, $id, $id !== (int) $actor->id
            && UserFollow::query()->where('follower_id', $actor->id)->where('followed_id', $id)->exists());
    }

    public function change(User $actor, int $id, bool $follow): ?array
    {
        return DB::transaction(function () use ($actor, $id, $follow): ?array {
            // Acquire individual row locks in the same order for both directions and operations.
            $ids = array_unique([(int) $actor->id, $id]);
            sort($ids, SORT_NUMERIC);
            foreach ($ids as $userId) {
                User::query()->whereKey($userId)->lockForUpdate()->first();
            }
            $current = AccountAccess::lock($actor, $follow);
            $this->verifiedActor($current);
            if ($id === (int) $current->id) {
                throw ValidationException::withMessages(['id' => ['You cannot follow or unfollow yourself.']]);
            }
            $pair = ['follower_id' => $current->id, 'followed_id' => $id];
            if (! $follow) {
                UserFollow::query()->where($pair)->delete();

                return null;
            }
            $this->subject($id);
            // Laravel's createOrFirst uses a savepoint for uniqueness races inside this transaction.
            $relationship = UserFollow::query()->firstOrCreate($pair);
            if ($relationship->wasRecentlyCreated) {
                app(SocialNotificationService::class)->recordFollow($current, $id);
            }

            return $this->state($current, $id, true);
        }, 3);
    }
}

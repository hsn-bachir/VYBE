<?php

namespace App\Services;

use App\Models\SocialNotification;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SocialNotificationService
{
    public static function canRead(User $user): bool
    {
        return $user->canAccessAccount() && $user->hasVerifiedEmail() && ! $user->invitation_pending;
    }

    private function recipient(User $user, bool $lock = false): User
    {
        $current = $lock ? AccountAccess::lock($user) : User::query()->find($user->id);
        abort_unless($current && self::canRead($current), 403, 'This account cannot access notifications.');

        return $current;
    }

    // Called only inside FollowService's transaction, with both users already locked.
    public function recordFollow(User $actor, int $recipient): void
    {
        SocialNotification::query()->firstOrCreate(['actor_id' => $actor->id, 'recipient_id' => $recipient, 'kind' => 'follow']);
    }

    private function visible(int $recipient): Builder
    {
        return DB::table('social_notifications as n')->join('users as actor', 'actor.id', '=', 'n.actor_id')
            ->where('n.recipient_id', $recipient)->where('n.kind', 'follow')
            ->whereIn('actor.account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
            ->whereNotNull('actor.email_verified_at')->where('actor.invitation_pending', false)
            ->where('actor.id', '<=', 2147483647);
    }

    public function unread(User $user): array
    {
        $current = $this->recipient($user);
        $row = $this->visible($current->id)->selectRaw('SUM(CASE WHEN n.read_at IS NULL THEN 1 ELSE 0 END) AS unread_count, MAX(n.id) AS boundary')->first();

        return ['unread_count' => (int) $row->unread_count, 'read_through_id' => $row->boundary === null ? null : (string) $row->boundary];
    }

    public function history(User $user, int $perPage, ?string $before): array
    {
        $current = $this->recipient($user);
        $boundary = $this->visible($current->id)->max('n.id');
        if ($boundary === null) {
            return ['entries' => collect(), 'meta' => ['per_page' => $perPage, 'next_before_id' => null, 'read_through_id' => null]];
        }
        $rows = $this->visible($current->id)->when($before !== null, fn (Builder $query) => $query->where('n.id', '<', $before))
            ->when($boundary !== null, fn (Builder $query) => $query->where('n.id', '<=', $boundary))
            ->select(['n.id', 'n.kind', 'n.created_at', 'n.read_at', 'actor.id as actor_id', 'actor.username', 'actor.avatar_url'])
            ->orderByDesc('n.id')->limit($perPage + 1)->get();
        $more = $rows->count() > $perPage;
        $entries = $rows->take($perPage)->values();

        return ['entries' => $entries, 'meta' => ['per_page' => $perPage,
            'next_before_id' => $more ? (string) $entries->last()->id : null,
            'read_through_id' => $boundary === null ? null : (string) $boundary]];
    }

    public function read(User $user, string $id, bool $all = false): void
    {
        DB::transaction(function () use ($user, $id, $all): void {
            $current = $this->recipient($user, true);
            $query = DB::table('social_notifications')->where('recipient_id', $current->id)->where('kind', 'follow')
                ->whereExists(function (Builder $actors): void {
                    $actors->selectRaw('1')->from('users as actor')->whereColumn('actor.id', 'social_notifications.actor_id')
                        ->whereIn('actor.account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
                        ->whereNotNull('actor.email_verified_at')->where('actor.invitation_pending', false)->where('actor.id', '<=', 2147483647);
                });
            if ($all) {
                $query->where('id', '<=', $id);
            } else {
                $query->where('id', $id);
                abort_unless((clone $query)->exists(), 404, 'Not found.');
            }
            $query->whereNull('read_at')->update(['read_at' => now()]);
        }, 3);
    }
}

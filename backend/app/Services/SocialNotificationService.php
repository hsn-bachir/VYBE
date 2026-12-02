<?php

namespace App\Services;

use App\Models\Report;
use App\Models\SocialNotification;
use App\Models\User;
use App\Services\MovieNights\MovieNightNotificationService;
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
        if (DB::transactionLevel() < 1 || ! $actor->exists || $actor->id === null || (int) $actor->id === $recipient) {
            throw new \LogicException('Follow notification requires the locked actor and recipient transaction.');
        }
        SocialNotification::query()->firstOrCreate(['actor_id' => $actor->id, 'recipient_id' => $recipient, 'kind' => 'follow']);
    }

    public function recordReportReviewed(Report $report, ?User $recipient): void
    {
        if (DB::transactionLevel() < 1 || ! $report->exists || $report->id === null || ! in_array($report->status, ['resolved', 'dismissed'], true)
            || $report->reporter_id !== null && (int) $report->reporter_id !== (int) $recipient?->id) {
            throw new \LogicException('Report notification requires the locked, closed owner source.');
        }
        if ($report->reporter_id === null || ! $recipient || ! self::canRead($recipient)) {
            return;
        }
        SocialNotification::query()->firstOrCreate(['report_id' => $report->id, 'recipient_id' => $recipient->id, 'kind' => 'report_reviewed'], ['actor_id' => null]);
    }

    private function authorizedSources(Builder $query, string $table): Builder
    {
        return $query->where(function (Builder $kinds) use ($table): void {
            $kinds->where(function (Builder $follow) use ($table): void {
                $follow->where($table.'.kind', 'follow')->whereNull($table.'.report_id')->whereNotNull($table.'.actor_id')
                    ->whereNull($table.'.movie_night_id')->whereNull($table.'.movie_night_invitation_id')->whereNull($table.'.movie_night_event_sequence')
                    ->whereExists(function (Builder $actors) use ($table): void {
                        $actors->selectRaw('1')->from('users as eligible_actor')->whereColumn('eligible_actor.id', $table.'.actor_id')
                            ->whereIn('eligible_actor.account_status', [User::STATUS_ACTIVE, User::STATUS_RESTRICTED])
                            ->whereNotNull('eligible_actor.email_verified_at')->where('eligible_actor.invitation_pending', false)->where('eligible_actor.id', '<=', 2147483647);
                    });
            })->orWhere(function (Builder $system) use ($table): void {
                $system->where($table.'.kind', 'report_reviewed')->whereNull($table.'.actor_id')->whereNotNull($table.'.report_id')
                    ->whereNull($table.'.movie_night_id')->whereNull($table.'.movie_night_invitation_id')->whereNull($table.'.movie_night_event_sequence')
                    ->whereExists(function (Builder $reports) use ($table): void {
                        $reports->selectRaw('1')->from('reports as source')->whereColumn('source.id', $table.'.report_id')
                            ->whereColumn('source.reporter_id', $table.'.recipient_id')->whereIn('source.status', ['resolved', 'dismissed']);
                    });
            })->orWhere(function (Builder $movie) use ($table): void {
                $movie->whereIn($table.'.kind', MovieNightNotificationService::KINDS)
                    ->whereNull($table.'.actor_id')->whereNull($table.'.report_id')
                    ->where($table.'.movie_night_event_sequence', '>', 0)
                    ->whereExists(function (Builder $night) use ($table): void {
                        $night->selectRaw('1')->from('movie_nights as event')->whereColumn('event.id', $table.'.movie_night_id')
                            ->whereColumn($table.'.movie_night_event_sequence', '<=', 'event.notification_sequence')
                            ->where(function (Builder $audience) use ($table): void {
                                $audience->where(function (Builder $rsvp) use ($table): void {
                                    $rsvp->whereIn($table.'.kind', ['movie_night_invitation_accepted', 'movie_night_invitation_declined'])
                                        ->whereColumn('event.host_user_id', $table.'.recipient_id')
                                        ->whereExists(function (Builder $source) use ($table): void {
                                            $source->selectRaw('1')->from('movie_night_invitations as source_invitation')
                                                ->whereColumn('source_invitation.id', $table.'.movie_night_invitation_id')
                                                ->whereColumn('source_invitation.movie_night_id', 'event.id');
                                        });
                                })->orWhere(function (Builder $member) use ($table): void {
                                    $member->whereColumn('event.host_user_id', '<>', $table.'.recipient_id')
                                        ->whereExists(function (Builder $invitation) use ($table): void {
                                            $invitation->selectRaw('1')->from('movie_night_invitations as membership')
                                                ->whereColumn('membership.movie_night_id', 'event.id')
                                                ->whereColumn('membership.invited_user_id', $table.'.recipient_id')
                                                ->where(function (Builder $kind) use ($table): void {
                                                    $kind->where(fn (Builder $q) => $q->where($table.'.kind', 'movie_night_invitation')
                                                        ->whereColumn('membership.id', $table.'.movie_night_invitation_id'))
                                                        ->orWhere(fn (Builder $q) => $q->where($table.'.kind', 'movie_night_winner_selected')
                                                            ->where('event.status', 'finalized')->where('membership.rsvp_status', 'accepted')->whereNull($table.'.movie_night_invitation_id'))
                                                        ->orWhere(fn (Builder $q) => $q->where($table.'.kind', 'movie_night_cancelled')
                                                            ->where('event.status', 'cancelled')->whereNull($table.'.movie_night_invitation_id'))
                                                        ->orWhere(fn (Builder $q) => $q->where($table.'.kind', 'movie_night_rescheduled')->whereNull($table.'.movie_night_invitation_id'));
                                                });
                                        });
                                });
                            });
                    });
            });
        });
    }

    private function visible(int $recipient): Builder
    {
        return $this->authorizedSources(DB::table('social_notifications as n')->where('n.recipient_id', $recipient), 'n');
    }

    public function unread(User $user): array
    {
        $current = $this->recipient($user);
        $row = $this->visible($current->id)->selectRaw('SUM(CASE WHEN n.read_at IS NULL THEN 1 ELSE 0 END) AS unread_count, MAX(n.id) AS boundary')->first();

        return ['unread_count' => (int) $row->unread_count, 'read_through_id' => $row->boundary === null ? null : (string) $row->boundary];
    }

    public function history(User $user, int $perPage, ?string $before, string $category = 'all'): array
    {
        $current = $this->recipient($user);
        $boundary = $this->visible($current->id)->max('n.id');
        if ($boundary === null) {
            return ['entries' => collect(), 'meta' => ['per_page' => $perPage, 'next_before_id' => null, 'read_through_id' => null]];
        }
        $rows = $this->visible($current->id)->leftJoin('users as actor', 'actor.id', '=', 'n.actor_id')
            ->leftJoin('movie_nights as notification_night', 'notification_night.id', '=', 'n.movie_night_id')
            ->leftJoin('movie_night_invitations as notification_membership', function ($join) use ($current): void {
                $join->on('notification_membership.movie_night_id', '=', 'n.movie_night_id')->where('notification_membership.invited_user_id', $current->id);
            })
            ->when($category !== 'all', fn (Builder $query) => $query->whereIn('n.kind', $category === 'social' ? ['follow'] : ['report_reviewed', ...MovieNightNotificationService::KINDS]))
            ->when($before !== null, fn (Builder $query) => $query->where('n.id', '<', $before))
            ->when($boundary !== null, fn (Builder $query) => $query->where('n.id', '<=', $boundary))
            ->select(['n.id', 'n.kind', 'n.created_at', 'n.read_at', 'actor.id as actor_id', 'actor.username', 'actor.avatar_url',
                'notification_night.id as night_id', 'notification_night.title as night_title', 'notification_night.starts_at as night_starts_at',
                'notification_night.timezone as night_timezone', 'notification_night.status as night_status',
                'notification_night.host_user_id as night_host', 'notification_membership.rsvp_status as night_rsvp'])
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
            $query = $this->authorizedSources(DB::table('social_notifications')->where('recipient_id', $current->id), 'social_notifications');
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

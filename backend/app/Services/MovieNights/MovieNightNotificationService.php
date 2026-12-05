<?php

namespace App\Services\MovieNights;

use App\Enums\MovieNightRsvp;
use App\Models\MovieNight;
use App\Models\MovieNightInvitation;
use App\Models\User;
use App\Services\SocialNotificationService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;

class MovieNightNotificationService
{
    public const KINDS = ['movie_night_invitation', 'movie_night_invitation_accepted', 'movie_night_invitation_declined',
        'movie_night_winner_selected', 'movie_night_cancelled', 'movie_night_rescheduled'];

    /** Discovery precedes the transaction: do not pin a MySQL repeatable-read snapshot. */
    public function usersToLock(User $actor, int $nightId, string $kind, ?int $target = null): array
    {
        if (! in_array($kind, self::KINDS, true)) {
            throw new LogicException('Unsupported Movie Night notification kind.');
        }
        $night = MovieNight::query()->forMember($actor)->find($nightId);
        $ids = [$actor->id];
        if ($night) {
            $ids = array_merge($ids, $this->recipients($night, $kind, $target, false));
        }
        $ids = array_unique(array_map('intval', $ids));
        sort($ids, SORT_NUMERIC);

        return $ids;
    }

    /** The entire sorted set must be locked before AccountAccess or any event lock. */
    public function lockUsers(array $ids): Collection
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Recipient locks require the source transaction.');
        }
        $users = collect();
        foreach ($ids as $id) {
            $user = User::query()->whereKey($id)->lockForUpdate()->first();
            if ($user) {
                $users->put($id, $user);
            }
        }

        return $users;
    }

    /** Source services retain authorization and the exclusive parent-event serialization lock. */
    public function record(MovieNight $night, User $actor, string $kind, Collection $locked, ?MovieNightInvitation $invitation = null): void
    {
        $this->assertTransaction($kind);
        if (! $night->exists || ($invitation && $invitation->movie_night_id !== $night->id)) {
            throw new LogicException('Movie Night notification source is inconsistent.');
        }
        $ids = array_values(array_diff($this->recipients($night, $kind, $invitation?->invited_user_id, true), [$actor->id]));
        // A new invite/RSVP may have changed the cohort while prelocks were acquired.
        // Never acquire another user lock after the event; roll back the source too.
        abort_if(array_diff($ids, $locked->keys()->all()) !== [], 409, 'Movie Night recipients changed. Please try again.');
        $invitationKind = in_array($kind, array_slice(self::KINDS, 0, 3), true);
        $rsvpKind = in_array($kind, ['movie_night_invitation_accepted', 'movie_night_invitation_declined'], true);
        if (! $actor->exists || ! $locked->has($actor->id) || $invitationKind !== ($invitation !== null)
            || ($rsvpKind && ($invitation->invited_user_id !== $actor->id
                || $invitation->rsvp_status->value !== ($kind === 'movie_night_invitation_accepted' ? 'accepted' : 'declined')))
            || (! $rsvpKind && $night->host_user_id !== $actor->id)
            || ($kind === 'movie_night_invitation' && $invitation->rsvp_status !== MovieNightRsvp::Pending)
            || ($kind === 'movie_night_winner_selected' && $night->status->value !== 'finalized')
            || ($kind === 'movie_night_cancelled' && $night->status->value !== 'cancelled')
            || ($kind === 'movie_night_rescheduled' && $night->status->value !== 'scheduled')) {
            throw new LogicException('Movie Night notification requires its authorized transitioned source.');
        }
        $sequence = (int) $night->notification_sequence + 1;
        // Internal ordering must not change event updated_at for invitation/RSVP writes.
        DB::table('movie_nights')->where('id', $night->id)->increment('notification_sequence');
        $night->setAttribute('notification_sequence', $sequence)->syncOriginalAttribute('notification_sequence');
        $rows = [];
        foreach ($ids as $id) {
            if (! SocialNotificationService::canRead($locked->get($id))) {
                continue;
            }
            $rows[] = ['recipient_id' => $id, 'actor_id' => null, 'report_id' => null, 'kind' => $kind,
                'movie_night_id' => $night->id, 'movie_night_invitation_id' => $invitation?->id,
                'movie_night_event_sequence' => $sequence, 'created_at' => now(), 'read_at' => null];
        }
        if ($rows !== []) {
            // Ordinary insert: a constraint/insertion failure must roll back the source mutation.
            DB::table('social_notifications')->insert($rows);
        }
    }

    private function recipients(MovieNight $night, string $kind, ?int $target, bool $fresh): array
    {
        if ($kind === 'movie_night_invitation') {
            return $target === null ? [] : [$target];
        }
        if (in_array($kind, ['movie_night_invitation_accepted', 'movie_night_invitation_declined'], true)) {
            return [$night->host_user_id];
        }
        $query = $night->invitations()->whereIn('rsvp_status', $kind === 'movie_night_winner_selected'
            ? [MovieNightRsvp::Accepted->value] : [MovieNightRsvp::Pending->value, MovieNightRsvp::Accepted->value]);
        if ($fresh) {
            $query->lockForUpdate();
        }
        $ids = $query->orderBy('id')->limit(201)->pluck('invited_user_id')->all();
        abort_if(count($ids) > 200, 409, 'Invitation limit reached.');

        return $ids;
    }

    private function assertTransaction(string $kind): void
    {
        if (DB::transactionLevel() < 1 || ! in_array($kind, self::KINDS, true)) {
            throw new LogicException('Movie Night notifications require a supported source transaction.');
        }
    }
}

<?php

namespace App\Observers;

use App\Models\User;
use App\Services\DiscussionRealtimeRevoker;

class DiscussionUserAccessObserver
{
    private const REVOKE_RELATION = '__discussion_revoke_realtime';

    public function __construct(private DiscussionRealtimeRevoker $revoker) {}

    public function updating(User $user): void
    {
        $user->unsetRelation(self::REVOKE_RELATION);

        if (! $user->isDirty(['email_verified_at', 'account_status', 'role', 'password_session_version'])) {
            return;
        }

        $persisted = User::query()->select([
            'id', 'email_verified_at', 'account_status', 'role', 'password_session_version',
        ])->find($user->id);
        if (! $persisted) {
            return;
        }

        $oldVerified = $persisted->email_verified_at !== null;
        $oldStatus = (string) $persisted->account_status;
        $oldRole = (string) $persisted->role;
        $wasPrivileged = in_array($oldRole, [User::ROLE_MODERATOR, User::ROLE_ADMIN], true);
        $isPrivileged = $user->canModerate();
        $lostAccountAccess = in_array($oldStatus, [User::STATUS_ACTIVE, User::STATUS_RESTRICTED], true)
            && ! $user->canAccessAccount();
        $lostModeratorRead = $wasPrivileged && (
            ! $isPrivileged
            || ($oldStatus === User::STATUS_ACTIVE && $user->account_status === User::STATUS_RESTRICTED)
        );
        $sessionsRevoked = $user->isDirty('password_session_version');

        $user->setRelation(self::REVOKE_RELATION,
            ($oldVerified && ! $user->hasVerifiedEmail()) || $lostAccountAccess || $lostModeratorRead || $sessionsRevoked
        );
    }

    public function updated(User $user): void
    {
        if ($user->relationLoaded(self::REVOKE_RELATION)
            && $user->getRelation(self::REVOKE_RELATION) === true) {
            $this->revoker->global((int) $user->id);
        }

        $user->unsetRelation(self::REVOKE_RELATION);
    }

    public function deleted(User $user): void
    {
        $this->revoker->global((int) $user->id);
    }
}

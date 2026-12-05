<?php

namespace App\Services;

use App\Models\ActivityPrivacySetting;
use App\Models\Collection;
use App\Models\MovieRating;
use App\Models\Review;
use App\Models\SocialActivity;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use LogicException;

class ActivityService
{
    public function record(User $actor, Review|MovieRating|Collection $source): void
    {
        $this->write($actor, $source, false);
    }

    public function replace(User $actor, MovieRating $source): void
    {
        $this->write($actor, $source, true);
    }

    public function remove(User $actor, Review|MovieRating|Collection $source): void
    {
        [$current, $persisted, $kind] = $this->context($actor, $source);
        $this->purge($current, $persisted, $kind);
    }

    private function context(User $actor, Review|MovieRating|Collection $source): array
    {
        if (DB::transactionLevel() < 1) {
            throw new LogicException('Activity changes must join the source transaction.');
        }
        // Reentrant with the source service's lock, and shared with consent revocation.
        $current = User::query()->whereKey($actor->getKey())->lockForUpdate()->first();
        $class = match (true) {
            $source instanceof Review => Review::class,
            $source instanceof MovieRating => MovieRating::class,
            $source instanceof Collection => Collection::class,
        };
        $persisted = $class::query()->whereKey($source->getKey())->lockForUpdate()->first();
        if (! $current || ! $persisted || (int) $persisted->user_id !== (int) $current->id) {
            throw new LogicException('Activity requires an existing source owned by its actor.');
        }
        $kind = match ($class) {
            Review::class => 'review', MovieRating::class => 'rating', Collection::class => 'collection',
        };

        return [$current, $persisted, $kind];
    }

    private function write(User $actor, Review|MovieRating|Collection $source, bool $replace): void
    {
        [$current, $persisted, $kind] = $this->context($actor, $source);
        if ($replace) {
            $this->purge($current, $persisted, $kind);
        }
        if (! $current->canWriteCommunity() || ! $current->hasVerifiedEmail() || $current->invitation_pending
            || ($persisted instanceof Review && $persisted->visibility !== 'visible')
            || ($persisted instanceof Collection && ($persisted->system_key !== null || $persisted->visibility !== Collection::PUBLIC))) {
            return;
        }
        // A locking read also avoids an older MySQL repeatable-read snapshot.
        $settings = ActivityPrivacySetting::query()->whereKey($current->id)->lockForUpdate()->first();
        if (! $settings?->{SocialActivity::PRIVACY_SETTINGS[$kind]}) {
            return;
        }
        $existing = SocialActivity::query()->where('kind', $kind)->where('source_id', $persisted->id)->first();
        if ($existing) {
            if ($existing->user_id !== (int) $current->id) {
                throw new LogicException('Activity source ownership is inconsistent.');
            }

            return;
        }
        $activity = new SocialActivity(['kind' => $kind, 'source_id' => $persisted->id, 'occurred_at' => now()]);
        $activity->user_id = $current->id;
        $activity->save();
    }

    private function purge(User $actor, Review|MovieRating|Collection $source, string $kind): void
    {
        SocialActivity::query()->where('user_id', $actor->id)->where('kind', $kind)->where('source_id', $source->id)->delete();
    }
}

<?php

namespace App\Services;

use App\Models\ActivityPrivacySetting;
use App\Models\SocialActivity;
use App\Models\User;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;

class ActivityPrivacyService
{
    private const KINDS = ['share_reviews' => 'review', 'share_ratings' => 'rating', 'share_collections' => 'collection'];

    private function verifiedActor(User $actor): void
    {
        abort_unless($actor->hasVerifiedEmail() && ! $actor->invitation_pending, 403, 'Your account is not verified.');
    }

    private function projection(User $actor, ActivityPrivacySetting $settings): array
    {
        return ['share_reviews' => $settings->share_reviews, 'share_ratings' => $settings->share_ratings,
            'share_collections' => $settings->share_collections, 'can_enable_sharing' => $actor->canWriteCommunity()];
    }

    public function read(User $actor): array
    {
        $current = User::query()->find($actor->id);
        if (! $current || ! $current->canAccessAccount()) {
            throw new HttpResponseException(response()->json([
                'message' => 'This account cannot access VYBE.',
                'code' => $current?->account_status === User::STATUS_BANNED ? 'ACCOUNT_BANNED' : 'ACCOUNT_DEACTIVATED',
            ], 403)->header('Cache-Control', 'no-store, private'));
        }
        $this->verifiedActor($current);

        return $this->projection($current, ActivityPrivacySetting::query()->find($current->id) ?? new ActivityPrivacySetting);
    }

    public function update(User $actor, array $preferences): array
    {
        return DB::transaction(function () use ($actor, $preferences): array {
            // All future recording paths must take this same user lock BEFORE checking consent.
            $current = AccountAccess::lock($actor, in_array(true, $preferences, true));
            $this->verifiedActor($current);
            $settings = ActivityPrivacySetting::query()->find($current->id) ?? new ActivityPrivacySetting;
            $settings->user_id = $current->id;
            $disabled = [];
            foreach (self::KINDS as $field => $kind) {
                if (array_key_exists($field, $preferences)) {
                    $settings->{$field} = $preferences[$field];
                    if ($preferences[$field] === false) {
                        $disabled[] = $kind;
                    }
                }
            }
            $settings->save();
            if ($disabled !== []) {
                SocialActivity::query()->where('user_id', $current->id)->whereIn('kind', $disabled)->delete();
            }

            return $this->projection($current, $settings);
        }, 3);
    }
}

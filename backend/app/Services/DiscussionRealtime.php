<?php

namespace App\Services;

class DiscussionRealtime
{
    public function configured(): bool
    {
        if (! config('discussions.realtime.enabled') || config('broadcasting.default') !== 'reverb') {
            return false;
        }

        foreach (['app_id', 'key', 'secret'] as $field) {
            if (! is_string(config("broadcasting.connections.reverb.{$field}"))
                || trim(config("broadcasting.connections.reverb.{$field}")) === '') {
                return false;
            }
        }

        if (! is_string(config('broadcasting.connections.reverb.options.host'))
            || trim(config('broadcasting.connections.reverb.options.host')) === '') {
            return false;
        }

        $origins = config('reverb.apps.apps.0.allowed_origins');

        return is_array($origins) && $origins !== []
            && collect($origins)->every(fn ($origin): bool => $this->safeOrigin($origin));
    }

    public function channel(int $roomId): string
    {
        return "discussion.room.{$roomId}";
    }

    private function safeOrigin(mixed $origin): bool
    {
        if (! is_string($origin) || trim($origin) !== $origin || $origin === '' || str_contains($origin, '*')) {
            return false;
        }

        if ($origin !== strtolower($origin)
            || str_contains($origin, '://')
            || str_contains($origin, ':')
            || str_contains($origin, '/')
            || str_contains($origin, '?')
            || str_contains($origin, '#')
            || str_contains($origin, '@')) {
            return false;
        }

        return filter_var($origin, FILTER_VALIDATE_IP) !== false
            || filter_var($origin, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) !== false;
    }
}

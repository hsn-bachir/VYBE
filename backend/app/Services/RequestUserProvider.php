<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Auth\EloquentUserProvider;
use Illuminate\Http\Request;

class RequestUserProvider extends EloquentUserProvider
{
    public const SESSION_LOOKUP = self::class.'.session_lookup';

    public function retrieveById($identifier)
    {
        $user = parent::retrieveById($identifier);
        if ($user instanceof User && app()->bound('request') && app('request') instanceof Request) {
            app('request')->attributes->set(self::SESSION_LOOKUP, $user);
        }

        return $user;
    }
}

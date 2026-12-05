<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\DiscussionTiming;
use App\Services\RequestUserProvider;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureAccountAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (! $user) {
            return response()->json(['message' => 'Unauthenticated.'], 401)->header('Cache-Control', 'no-store, private');
        }
        // The session provider already read the current row on this request.
        // A guard-provided model without that request-local proof is reloaded.
        $current = $request->attributes->get(RequestUserProvider::SESSION_LOOKUP) === $user
            ? $user : User::query()->find($user->getKey());
        if (! $current) {
            return response()->json(['message' => 'Unauthenticated.'], 401)->header('Cache-Control', 'no-store, private');
        }
        if (config('firebase_auth.mode') === 'firebase' && ! $current->firebase_uid) {
            Auth::guard('web')->logoutCurrentDevice();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json(['message' => 'Unauthenticated.'], 401)->header('Cache-Control', 'no-store, private');
        }
        if (! $current->canAccessAccount()) {
            $code = $current->account_status === User::STATUS_BANNED ? 'ACCOUNT_BANNED' : 'ACCOUNT_DEACTIVATED';

            return response()->json(['message' => 'This account cannot access VYBE.', 'code' => $code], 403)
                ->header('Cache-Control', 'no-store, private');
        }
        if ($current->password_session_version !== null && (! $request->hasSession()
            || ! hash_equals($current->password_session_version, (string) $request->session()->get('password_session_version', '')))) {
            Auth::guard('web')->logoutCurrentDevice();
            if ($request->hasSession()) {
                $request->session()->invalidate();
                $request->session()->regenerateToken();
            }

            return response()->json(['message' => 'Unauthenticated.'], 401)->header('Cache-Control', 'no-store, private');
        }
        $request->setUserResolver(fn (?string $guard = null) => $current);
        if ($request->isMethod('POST') && $request->is('api/v1/discussion-rooms/*/messages')) {
            if (defined('LARAVEL_START')) {
                DiscussionTiming::mark($request->input('client_nonce'), 'core_start', LARAVEL_START);
            }
            DiscussionTiming::mark($request->input('client_nonce'), 'authenticated');
        }

        return $next($request);
    }
}

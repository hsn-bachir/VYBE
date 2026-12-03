<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Auth\LoginRequest;
use App\Http\Requests\Auth\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use App\Services\DiscussionRealtimeRevoker;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    public function register(RegisterRequest $request)
    {
        abort_if(config('firebase_auth.mode') === 'firebase', 409, 'Registration is being migrated to Firebase.');
        try {
            $user = User::create($request->safe()->only(['username', 'email', 'password']));
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['username' => ['The username or email is already taken.']]);
        }

        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        if ($user->password_session_version !== null) {
            $request->session()->put('password_session_version', $user->password_session_version);
        }
        event(new Registered($user));

        return (new UserResource($user))->response()->setStatusCode(201);
    }

    public function login(LoginRequest $request)
    {
        abort_if(config('firebase_auth.mode') === 'firebase', 404);
        if (! Auth::guard('web')->attempt($request->validated())) {
            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        if (! Auth::guard('web')->user()->canAccessAccount()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json(['message' => 'Invalid email or password.'], 401);
        }

        $request->session()->regenerate();

        $user = Auth::guard('web')->user();
        if ($user->password_session_version !== null) {
            $request->session()->put('password_session_version', $user->password_session_version);
        }

        return new UserResource($user);
    }

    public function me(Request $request): UserResource
    {
        return new UserResource($request->user());
    }

    public function logout(Request $request, DiscussionRealtimeRevoker $realtimeRevoker)
    {
        if ($request->user()) {
            $realtimeRevoker->global((int) $request->user()->id);
        }
        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->noContent();
    }
}

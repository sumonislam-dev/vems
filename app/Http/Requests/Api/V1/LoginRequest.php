<?php

namespace App\Http\Requests\Api\V1;

use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Requests\Auth\LoginRequest as WebLoginRequest;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * Mobile app login. Same rules as the web login form (username or email,
 * active accounts only, same rate limit and messages), but it only checks
 * the credentials and returns the user: no session is started, the caller
 * issues a token instead.
 */
class LoginRequest extends WebLoginRequest
{
    public function rules(): array
    {
        return array_merge(parent::rules(), [
            // Names the token, so a user can see and revoke each phone separately
            'device_name' => ['required', 'string', 'max:255'],
        ]);
    }

    /**
     * @throws ValidationException
     */
    public function authenticatedUser(): User
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->credentials();
        $provider = Auth::guard('web')->getProvider();
        $user = $provider->retrieveByCredentials($credentials);

        if (! $user || ! $provider->validateCredentials($user, $credentials)) {
            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages(['login' => self::FAILED_MESSAGE]);
        }

        // Right password, but the account is switched off
        if ($user->status !== 'active') {
            throw ValidationException::withMessages(['login' => EnsureUserIsActive::MESSAGE]);
        }

        RateLimiter::clear($this->throttleKey());

        return $user;
    }
}

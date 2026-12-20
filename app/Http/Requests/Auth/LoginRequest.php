<?php

namespace App\Http\Requests\Auth;

use App\Http\Middleware\EnsureUserIsActive;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LoginRequest extends FormRequest
{
    public const FAILED_MESSAGE = 'These credentials do not match our records.';

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'login' => ['required', 'string'],
            'password' => ['required', 'string'],
        ];
    }

    /**
     * Get custom attributes for validator errors.
     *
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return [
            'login' => 'username or email',
        ];
    }

    /**
     * Get the error messages for the defined validation rules.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'login.required' => 'Please enter your username or email address.',
        ];
    }

    /**
     * Attempt to authenticate the request's credentials.
     *
     * @throws ValidationException
     */
    public function authenticate(): void
    {
        $this->ensureIsNotRateLimited();

        $credentials = $this->credentials();

        // Only active accounts may sign in; inactive/suspended ones are
        // turned away without being logged in at all
        $isActive = fn ($user) => $user->status === 'active';

        if (! Auth::attemptWhen($credentials, $isActive, $this->boolean('remember'))) {
            $user = Auth::getLastAttempted();

            // Right password, but the account is switched off
            if ($user && ! $isActive($user) && Auth::getProvider()->validateCredentials($user, $credentials)) {
                throw ValidationException::withMessages(['login' => EnsureUserIsActive::MESSAGE]);
            }

            RateLimiter::hit($this->throttleKey());

            throw ValidationException::withMessages([
                'login' => self::FAILED_MESSAGE,
            ]);
        }

        RateLimiter::clear($this->throttleKey());
    }

    /**
     * The credentials to check: the login field is matched against the
     * email column when it looks like an email, otherwise the username.
     *
     * @return array{email?: string, username?: string, password: string}
     */
    protected function credentials(): array
    {
        $login = (string) $this->input('login');
        $field = filter_var($login, FILTER_VALIDATE_EMAIL) ? 'email' : 'username';

        return [
            $field => $login,
            'password' => (string) $this->input('password'),
        ];
    }

    /**
     * Ensure the login request is not rate limited.
     *
     * @throws ValidationException
     */
    public function ensureIsNotRateLimited(): void
    {
        if (! RateLimiter::tooManyAttempts($this->throttleKey(), 5)) {
            return;
        }

        event(new Lockout($this));

        $seconds = RateLimiter::availableIn($this->throttleKey());

        // On 'login', the field the login form shows errors for
        throw ValidationException::withMessages([
            'login' => __('auth.throttle', [
                'seconds' => $seconds,
                'minutes' => ceil($seconds / 60),
            ]),
        ]);
    }

    /**
     * Get the rate limiting throttle key for the request.
     */
    public function throttleKey(): string
    {
        return Str::transliterate(Str::lower($this->string('login')).'|'.$this->ip());
    }
}

<?php

use App\Http\Middleware\EnsureUserIsActive;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

function apiUser(array $overrides = []): User
{
    return User::create(array_merge([
        'email_verified_at' => now(),
        'name' => 'Rahim Driver',
        'username' => 'rahim',
        'email' => 'rahim@example.com',
        'employee_id' => 'E-0042',
        'user_type' => 'driver',
        'driver_status' => 'available',
        'status' => 'active',
        'password' => Hash::make('secret-pass'),
    ], $overrides));
}

function apiLogin(array $overrides = []): TestResponse
{
    return test()->postJson('/api/v1/auth/login', array_merge([
        'login' => 'rahim',
        'password' => 'secret-pass',
        'device_name' => 'Pixel 7',
    ], $overrides));
}

it('logs in with a username and returns a token, the user, roles and permissions', function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'view-own-trips', 'guard_name' => 'web']);
    Role::firstOrCreate(['name' => 'driver', 'guard_name' => 'web'])->givePermissionTo('view-own-trips');
    apiUser()->assignRole('driver');

    apiLogin()
        ->assertOk()
        ->assertJsonPath('token_type', 'Bearer')
        ->assertJsonPath('user.username', 'rahim')
        ->assertJsonPath('user.employee_id', 'E-0042')
        ->assertJsonPath('user.driver_status', 'available')
        ->assertJsonPath('roles', ['driver'])
        ->assertJsonPath('permissions', ['view-own-trips'])
        ->assertJsonStructure(['token', 'expires_at', 'user' => ['id', 'name', 'email', 'department', 'attendance_mode']])
        ->assertJsonMissingPath('user.password');

    $token = PersonalAccessToken::sole();
    expect($token->name)->toBe('Pixel 7')
        ->and($token->expires_at)->not->toBeNull();
});

it('logs in with an email too', function () {
    apiUser();

    apiLogin(['login' => 'rahim@example.com'])->assertOk();
});

it('records the login like a web login does', function () {
    $user = apiUser();

    apiLogin()->assertOk();

    expect($user->fresh()->last_login_at)->not->toBeNull();
});

it('refuses a wrong password with a 422 and no token', function () {
    apiUser();

    apiLogin(['password' => 'wrong'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['login' => 'These credentials do not match our records.']);

    expect(PersonalAccessToken::count())->toBe(0);
});

it('refuses an inactive account even with the right password', function () {
    apiUser(['status' => 'inactive']);

    apiLogin()
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['login' => EnsureUserIsActive::MESSAGE]);

    expect(PersonalAccessToken::count())->toBe(0);
});

it('requires a device name', function () {
    apiUser();

    apiLogin(['device_name' => ''])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('device_name');
});

it('locks the login after 5 failed attempts', function () {
    apiUser();

    foreach (range(1, 5) as $attempt) {
        apiLogin(['password' => 'wrong'])->assertUnprocessable();
    }

    // Even the right password is refused while locked
    apiLogin()
        ->assertUnprocessable()
        ->assertJsonValidationErrors('login');

    expect(PersonalAccessToken::count())->toBe(0);
});

it('returns the profile for a valid token', function () {
    apiUser();
    $token = apiLogin()->json('token');

    $this->withToken($token)
        ->getJson('/api/v1/auth/me')
        ->assertOk()
        ->assertJsonPath('user.username', 'rahim')
        ->assertJsonMissingPath('token');
});

it('answers 401 in JSON without a token, even without an Accept header', function () {
    $this->get('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('message', 'Unauthenticated.');
});

it('logs out only the current device', function () {
    apiUser();
    $phone = apiLogin()->json('token');
    $tablet = apiLogin(['device_name' => 'Tablet'])->json('token');

    $this->withToken($phone)->postJson('/api/v1/auth/logout')->assertNoContent();
    $this->app['auth']->forgetGuards();

    $this->withToken($phone)->getJson('/api/v1/auth/me')->assertUnauthorized();
    $this->app['auth']->forgetGuards();

    $this->withToken($tablet)->getJson('/api/v1/auth/me')->assertOk();
});

it('ends every session of a user deactivated after logging in', function () {
    $user = apiUser();
    $token = apiLogin()->json('token');
    $user->update(['status' => 'inactive']);

    $this->withToken($token)
        ->getJson('/api/v1/auth/me')
        ->assertUnauthorized()
        ->assertJsonPath('message', EnsureUserIsActive::MESSAGE);

    expect($user->tokens()->count())->toBe(0);
});

it('refuses an expired token', function () {
    apiUser();
    $token = apiLogin()->json('token');

    $this->travel(31)->days();

    $this->withToken($token)->getJson('/api/v1/auth/me')->assertUnauthorized();
});

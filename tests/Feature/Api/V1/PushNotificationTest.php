<?php

use App\Jobs\SendExpoPushNotifications;
use App\Models\Department;
use App\Models\DeviceToken;
use App\Models\User;
use App\Notifications\AlertNotification;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
 * Push tokens, push sending through Expo, and the notifications inbox.
 */

const EXPO_URL = 'https://exp.host/--/api/v2/push/send';

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();
});

function apiPushUser(string $username, string $role = 'employee', array $attributes = []): User
{
    return User::create(array_merge([
        'email_verified_at' => now(),
        'name' => ucfirst($username),
        'username' => $username,
        'email' => $username.'@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ], $attributes))->assignRole($role);
}

function apiPushDevice(User $user, string $token = 'ExponentPushToken[abc123]'): DeviceToken
{
    return DeviceToken::create(['user_id' => $user->id, 'token' => $token, 'platform' => 'android']);
}

function fakeExpo(array $tickets = [['status' => 'ok', 'id' => 'ticket-1']], int $status = 200): void
{
    Http::fake([EXPO_URL => Http::response($status === 200 ? ['data' => $tickets] : ['errors' => [['code' => 'INTERNAL']]], $status)]);
}

// --- Registering a phone ---------------------------------------------------------

it('registers the phone\'s push token against the current login, once', function () {
    $user = apiPushUser('emp1');
    $login = $user->createToken('phone');

    $this->withToken($login->plainTextToken)
        ->postJson('/api/v1/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'android', 'device_name' => 'Pixel 7'])
        ->assertCreated()
        ->assertJsonPath('data.platform', 'android')
        ->assertJsonPath('data.device_name', 'Pixel 7');

    $this->withToken($login->plainTextToken)
        ->postJson('/api/v1/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'android'])
        ->assertOk();

    $device = DeviceToken::sole();
    expect($device->user_id)->toBe($user->id)
        ->and($device->personal_access_token_id)->toBe($login->accessToken->id)
        ->and($device->last_seen_at)->not->toBeNull();
});

it('refuses something that is not an Expo push token', function () {
    Sanctum::actingAs(apiPushUser('emp1'));

    $this->postJson('/api/v1/devices', ['token' => 'not-a-token', 'platform' => 'windows'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['token', 'platform']);
});

it('moves a token to the user who logs in on that phone next', function () {
    $first = apiPushUser('emp1');
    apiPushDevice($first);
    $second = apiPushUser('emp2');

    $this->withToken($second->createToken('phone')->plainTextToken)
        ->postJson('/api/v1/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'android'])
        ->assertOk();

    expect(DeviceToken::sole()->user_id)->toBe($second->id);
});

it('forgets the phone when the user logs out', function () {
    $user = apiPushUser('emp1');
    $phone = $user->createToken('phone')->plainTextToken;
    $this->withToken($phone)->postJson('/api/v1/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'ios'])->assertCreated();
    $this->app['auth']->forgetGuards();

    $this->withToken($phone)->postJson('/api/v1/auth/logout')->assertNoContent();

    expect(DeviceToken::count())->toBe(0);
});

it('forgets the phone when the account is deactivated', function () {
    $user = apiPushUser('emp1');
    $phone = $user->createToken('phone')->plainTextToken;
    $this->withToken($phone)->postJson('/api/v1/devices', ['token' => 'ExponentPushToken[abc123]', 'platform' => 'android'])->assertCreated();
    $this->app['auth']->forgetGuards();
    $user->update(['status' => 'inactive']);

    $this->withToken($phone)->getJson('/api/v1/auth/me')->assertUnauthorized();

    expect(DeviceToken::count())->toBe(0);
});

it('stops pushes to a phone on request, only for the user\'s own token', function () {
    $user = apiPushUser('emp1');
    apiPushDevice($user, 'ExponentPushToken[mine]');
    apiPushDevice(apiPushUser('emp2'), 'ExponentPushToken[theirs]');
    Sanctum::actingAs($user);

    $this->deleteJson('/api/v1/devices', ['token' => 'ExponentPushToken[theirs]'])->assertNoContent();
    $this->deleteJson('/api/v1/devices', ['token' => 'ExponentPushToken[mine]'])->assertNoContent();

    expect(DeviceToken::pluck('token')->all())->toBe(['ExponentPushToken[theirs]']);
});

// --- Sending ----------------------------------------------------------------------

it('pushes a notification to every phone of the recipient, with the ids the app needs', function () {
    fakeExpo([['status' => 'ok', 'id' => 'a'], ['status' => 'ok', 'id' => 'b']]);
    $user = apiPushUser('emp1');
    apiPushDevice($user, 'ExponentPushToken[phone]');
    apiPushDevice($user, 'ExponentPushToken[tablet]');

    $user->notify(new AlertNotification('trip_cancelled', 'Trip TRP-1 was cancelled.', 'https://vems.test/trips/7', ['trip_id' => 7]));

    // The bell gets the same notification, with the trip id
    $bell = $user->notifications()->sole();
    expect($bell->data['trip_id'])->toBe(7);

    Http::assertSentCount(1);
    Http::assertSent(function (HttpRequest $request) use ($bell) {
        $messages = json_decode($request->body(), true);

        return $request->url() === EXPO_URL
            && collect($messages)->pluck('to')->all() === ['ExponentPushToken[phone]', 'ExponentPushToken[tablet]']
            && $messages[0]['body'] === 'Trip TRP-1 was cancelled.'
            && $messages[0]['data']['type'] === 'trip_cancelled'
            && $messages[0]['data']['trip_id'] === 7
            // The bell's id, so a tapped push can mark it read
            && $messages[0]['data']['notification_id'] === $bell->id;
    });
});

it('pushes a new trip request from the app to the department head\'s phone', function () {
    fakeExpo();
    $head = apiPushUser('head1', 'department-head');
    apiPushDevice($head);
    $department = Department::create(['name' => 'Inspection', 'code' => 'INS', 'head_id' => $head->id]);
    Sanctum::actingAs(apiPushUser('emp1', 'employee', ['department_id' => $department->id]));

    $tripId = $this->postJson('/api/v1/trips', [
        'trip_type' => 'training',
        'priority' => 'medium',
        'department_id' => $department->id,
        'scheduled_date' => today()->addDay()->toDateString(),
        'scheduled_start_time' => '09:00',
        'scheduled_end_time' => '12:00',
    ])->assertCreated()->json('data.id');

    Http::assertSent(function (HttpRequest $request) use ($tripId) {
        $message = json_decode($request->body(), true)[0];

        return str_starts_with($message['body'], 'New trip request') && $message['data']['trip_id'] === $tripId;
    });
});

it('sends nothing to a user without a phone, or when push is turned off', function () {
    fakeExpo();
    apiPushUser('nophone')->notify(new AlertNotification('x', 'Hello'));

    config(['services.expo.enabled' => false]);
    $user = apiPushUser('emp1');
    apiPushDevice($user);
    $user->notify(new AlertNotification('x', 'Hello'));

    Http::assertNothingSent();
    expect($user->notifications()->count())->toBe(1);
});

it('deletes a token Expo says is no longer registered', function () {
    $user = apiPushUser('emp1');
    apiPushDevice($user, 'ExponentPushToken[gone]');
    apiPushDevice($user, 'ExponentPushToken[alive]');
    fakeExpo([
        ['status' => 'error', 'message' => 'not registered', 'details' => ['error' => 'DeviceNotRegistered']],
        ['status' => 'ok', 'id' => 'b'],
    ]);

    $user->notify(new AlertNotification('x', 'Hello'));

    expect(DeviceToken::pluck('token')->all())->toBe(['ExponentPushToken[alive]']);
});

it('keeps the action working when Expo is down', function () {
    fakeExpo(status: 503);
    $user = apiPushUser('emp1');
    apiPushDevice($user);

    $user->notify(new AlertNotification('x', 'Hello'));

    expect($user->notifications()->count())->toBe(1)
        ->and(DeviceToken::count())->toBe(1);
});

it('retries a failed batch when it runs on a real queue', function () {
    fakeExpo(status: 503);
    $job = new SendExpoPushNotifications([['to' => 'ExponentPushToken[abc123]', 'title' => 'VEMS', 'body' => 'Hello', 'data' => []]]);
    $job->setJob(Mockery::mock(Job::class));

    expect(fn () => $job->handle())->toThrow(RequestException::class);
});

// --- Inbox ------------------------------------------------------------------------

it('lists the user\'s notifications with the unread count, and marks them read', function () {
    $user = apiPushUser('emp1');
    $user->notify(new AlertNotification('trip_cancelled', 'Trip TRP-1 was cancelled.', null, ['trip_id' => 7]));
    $user->notify(new AlertNotification('trip_cancelled', 'Trip TRP-2 was cancelled.', null, ['trip_id' => 8]));
    apiPushUser('emp2')->notify(new AlertNotification('x', 'Not yours'));
    Sanctum::actingAs($user);

    $response = $this->getJson('/api/v1/notifications')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('meta.unread_count', 2)
        ->assertJsonPath('data.0.type', 'trip_cancelled')
        ->assertJsonPath('data.0.read_at', null);

    $id = collect($response->json('data'))->firstWhere('payload.trip_id', 7)['id'];

    $this->postJson("/api/v1/notifications/{$id}/read")
        ->assertOk()
        ->assertJsonPath('data.id', $id)
        ->assertJsonPath('data.payload.trip_id', 7);

    $this->getJson('/api/v1/notifications?unread=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('meta.unread_count', 1);

    $this->postJson('/api/v1/notifications/read-all')->assertNoContent();
    expect($user->unreadNotifications()->count())->toBe(0);
});

it('does not let a user mark someone else\'s notification read', function () {
    $other = apiPushUser('emp2');
    $other->notify(new AlertNotification('x', 'Not yours'));
    Sanctum::actingAs(apiPushUser('emp1'));

    $this->postJson('/api/v1/notifications/'.$other->notifications()->value('id').'/read')->assertNotFound();
});

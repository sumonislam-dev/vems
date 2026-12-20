<?php

use App\Models\AttendanceRecord;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
 * The attendance API, with the real roles from RolePermissionSeeder. The day
 * opens from a trip check-in, so the tests open it through the trips API.
 */

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();

    // Events carry real GPS points; never call Nominatim from a test
    Http::fake(['*nominatim.openstreetmap.org*' => Http::response(['display_name' => null], 200)]);
});

const ATTENDANCE_API_GPS = ['latitude' => 23.81, 'longitude' => 90.41];

function apiAttendanceUser(string $username, ?string $role = 'employee'): User
{
    $user = User::create([
        'email_verified_at' => now(),
        'name' => ucfirst($username),
        'username' => $username,
        'email' => $username.'@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);

    return $role ? $user->assignRole($role) : $user;
}

/** A started trip today with the user as a pending passenger */
function apiAttendanceTrip(User $passenger, string $tripType = 'training', string $status = 'in_progress'): TripPassenger
{
    $trip = Trip::create([
        'trip_number' => 'TRP-'.uniqid(),
        'requested_by' => $passenger->id,
        'priority' => 'medium',
        'scheduled_date' => today()->toDateString(),
        'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '17:00:00',
        'status' => $status,
        'trip_type' => $tripType,
    ]);

    return TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $passenger->id, 'status' => 'pending']);
}

/** Open the user's day the way the app does: check in on a counted trip */
function apiAttendanceOpenDay(User $user): TripPassenger
{
    $row = apiAttendanceTrip($user);

    test()->postJson("/api/v1/trips/{$row->trip_id}/passengers/{$row->id}/check-in", ATTENDANCE_API_GPS)->assertOk();

    return $row;
}

// --- Today ----------------------------------------------------------------------

it('shows a closed day with no buttons before any trip check-in', function () {
    $user = apiAttendanceUser('emp1');
    apiAttendanceTrip($user, 'training', 'approved');
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/attendance/today')
        ->assertOk()
        ->assertJsonPath('data.date', today()->toDateString())
        ->assertJsonPath('data.status', 'not_checked_in')
        ->assertJsonPath('data.day', null)
        ->assertJsonPath('data.actions', ['can_start_break' => false, 'can_end_break' => false, 'can_check_out' => false])
        ->assertJsonPath('data.trips.0.action', null)
        ->assertJsonPath('data.trips.0.counts_attendance', true);
});

it('opens the day from a trip check-in and offers a break and check-out', function () {
    $user = apiAttendanceUser('emp1');
    Sanctum::actingAs($user);
    $row = apiAttendanceOpenDay($user);

    $this->getJson('/api/v1/attendance/today')
        ->assertOk()
        ->assertJsonPath('data.status', 'checked_in')
        ->assertJsonPath('data.day.status', 'checked_in')
        ->assertJsonPath('data.day.used_transport', true)
        ->assertJsonPath('data.day.trip.id', $row->trip_id)
        ->assertJsonPath('data.day.events.0.event_type', 'check_in')
        ->assertJsonPath('data.actions', ['can_start_break' => true, 'can_end_break' => false, 'can_check_out' => true])
        ->assertJsonPath('data.trips.0.passenger_id', $row->id)
        ->assertJsonPath('data.trips.0.action', 'check_out');
});

it('marks a pick-up trip as not counting for attendance', function () {
    $user = apiAttendanceUser('emp1');
    apiAttendanceTrip($user, 'pick-up');
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/attendance/today')
        ->assertOk()
        ->assertJsonPath('data.trips.0.action', 'check_in')
        ->assertJsonPath('data.trips.0.counts_attendance', false);
});

// --- Breaks and check-out ---------------------------------------------------------

it('starts and ends a break', function () {
    $user = apiAttendanceUser('emp1');
    Sanctum::actingAs($user);
    apiAttendanceOpenDay($user);

    $this->postJson('/api/v1/attendance/break-start', ATTENDANCE_API_GPS + ['idempotency_key' => 'bs-1'])
        ->assertOk()
        ->assertJsonPath('data.status', 'on_break')
        ->assertJsonPath('event.event_type', 'break_start')
        ->assertJsonPath('event.idempotency_key', 'bs-1')
        ->assertJsonPath('actions', ['can_start_break' => false, 'can_end_break' => true, 'can_check_out' => true]);

    $this->postJson('/api/v1/attendance/break-end', ATTENDANCE_API_GPS)
        ->assertOk()
        ->assertJsonPath('data.status', 'checked_in')
        ->assertJsonPath('event.event_type', 'break_end');
});

it('refuses a break before the day opens with a 422 and the reason', function () {
    Sanctum::actingAs(apiAttendanceUser('emp1'));

    $this->postJson('/api/v1/attendance/break-start', ATTENDANCE_API_GPS)
        ->assertStatus(422)
        ->assertJsonPath('message', 'You must be checked in before starting a break.');

    expect(AttendanceRecord::count())->toBe(0);
});

it('closes the day and checks the user out of the trip still running', function () {
    $user = apiAttendanceUser('emp1');
    Sanctum::actingAs($user);
    $row = apiAttendanceOpenDay($user);

    $this->postJson('/api/v1/attendance/check-out', ATTENDANCE_API_GPS + ['idempotency_key' => 'out-1'])
        ->assertOk()
        ->assertJsonPath('data.status', 'checked_out')
        ->assertJsonPath('event.event_type', 'check_out')
        ->assertJsonPath('actions.can_check_out', false);

    expect($row->fresh()->status)->toBe('completed');
});

it('returns the first check-out when the app retries with the same key', function () {
    $user = apiAttendanceUser('emp1');
    Sanctum::actingAs($user);
    apiAttendanceOpenDay($user);
    $input = ATTENDANCE_API_GPS + ['idempotency_key' => 'out-retry'];

    $first = $this->postJson('/api/v1/attendance/check-out', $input)->assertOk()->json('event.id');

    $this->postJson('/api/v1/attendance/check-out', $input)
        ->assertOk()
        ->assertJsonPath('event.id', $first);

    expect(AttendanceRecord::first()->events()->where('event_type', 'check_out')->count())->toBe(1);
});

it('requires a location to check out', function () {
    $user = apiAttendanceUser('emp1');
    Sanctum::actingAs($user);
    apiAttendanceOpenDay($user);

    $this->postJson('/api/v1/attendance/check-out', [])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['latitude', 'longitude']);

    expect(AttendanceRecord::first()->status)->toBe('checked_in');
});

it('refuses a check-out when the day is already closed', function () {
    $user = apiAttendanceUser('emp1');
    Sanctum::actingAs($user);
    apiAttendanceOpenDay($user);
    $this->postJson('/api/v1/attendance/check-out', ATTENDANCE_API_GPS)->assertOk();

    $this->postJson('/api/v1/attendance/check-out', ATTENDANCE_API_GPS)
        ->assertStatus(422)
        ->assertJsonPath('message', 'You must be checked in before checking out.');
});

// --- History ----------------------------------------------------------------------

it('lists the user\'s own days, newest first, filtered by date', function () {
    $user = apiAttendanceUser('emp1');
    $other = apiAttendanceUser('emp2');
    foreach ([1, 2, 5] as $daysAgo) {
        AttendanceRecord::create(['user_id' => $user->id, 'work_date' => today()->subDays($daysAgo)->toDateString(), 'status' => 'checked_out']);
    }
    AttendanceRecord::create(['user_id' => $other->id, 'work_date' => today()->subDay()->toDateString(), 'status' => 'checked_out']);
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/attendance/history')
        ->assertOk()
        ->assertJsonCount(3, 'data')
        ->assertJsonPath('data.0.work_date', today()->subDay()->toDateString())
        ->assertJsonPath('data.2.work_date', today()->subDays(5)->toDateString())
        ->assertJsonStructure(['data', 'links', 'meta']);

    $this->getJson('/api/v1/attendance/history?from='.today()->subDays(3)->toDateString())
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $this->getJson('/api/v1/attendance/history?per_page=500')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['per_page']);
});

// --- Access -----------------------------------------------------------------------

it('needs a token and the capture-own-attendance permission', function () {
    $this->getJson('/api/v1/attendance/today')->assertUnauthorized();

    Sanctum::actingAs(apiAttendanceUser('norole', null));

    $this->getJson('/api/v1/attendance/today')->assertForbidden();
    $this->postJson('/api/v1/attendance/check-out', ATTENDANCE_API_GPS)->assertForbidden();
});

<?php

use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\TripPassengerEvent;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
 * The trips API, with the real roles from RolePermissionSeeder so the tests
 * check what drivers and employees can do in production.
 */

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();
});

function apiTripUser(string $username, string $role): User
{
    return User::create([
        'email_verified_at' => now(),
        'name' => ucfirst($username),
        'username' => $username,
        'email' => $username.'@example.com',
        'employee_id' => 'E-'.$username,
        'user_type' => $role === 'driver' ? 'driver' : 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ])->assignRole($role);
}

function apiTripVehicle(User $driver): Vehicle
{
    return Vehicle::create([
        'brand' => 'Toyota',
        'model' => 'Hiace',
        'registration_number' => 'DHK-'.uniqid(),
        'driver_id' => $driver->id,
        'is_active' => true,
    ]);
}

function apiTrip(User $requester, ?Vehicle $vehicle, array $overrides = []): Trip
{
    return Trip::create(array_merge([
        'trip_number' => 'TRP-'.uniqid(),
        'requested_by' => $requester->id,
        'priority' => 'medium',
        'scheduled_date' => today()->toDateString(),
        'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '09:00:00',
        'status' => 'approved',
        'vehicle_id' => $vehicle?->id,
    ], $overrides));
}

function apiPassenger(Trip $trip, User $user): TripPassenger
{
    return TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $user->id, 'status' => 'pending']);
}

const API_GPS = ['latitude' => 23.81, 'longitude' => 90.41];

// --- List and detail ---------------------------------------------------------

it('lists a driver\'s trips for today, and not other drivers\' trips', function () {
    $driver = apiTripUser('driver1', 'driver');
    $other = apiTripUser('driver2', 'driver');
    $requester = apiTripUser('emp1', 'employee');
    $mine = apiTrip($requester, apiTripVehicle($driver));
    apiTrip($requester, apiTripVehicle($other));
    apiTrip($requester, apiTripVehicle($driver), ['scheduled_date' => today()->addDays(3)->toDateString()]);

    Sanctum::actingAs($driver);

    $this->getJson('/api/v1/trips?scope=today')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $mine->id)
        ->assertJsonPath('data.0.driver.name', 'Driver1')
        ->assertJsonPath('data.0.scheduled_start_time', '08:00')
        ->assertJsonStructure(['data', 'links', 'meta']);
});

it('includes a trip left in progress from an earlier day in today\'s list', function () {
    $driver = apiTripUser('driver1', 'driver');
    $stale = apiTrip($driver, apiTripVehicle($driver), ['scheduled_date' => today()->subDay()->toDateString(), 'status' => 'in_progress']);

    Sanctum::actingAs($driver);

    $this->getJson('/api/v1/trips?scope=today')->assertJsonPath('data.0.id', $stale->id);
});

it('lists an employee\'s trips as a passenger, split into upcoming and history', function () {
    $employee = apiTripUser('emp1', 'employee');
    $requester = apiTripUser('emp2', 'employee');
    $driver = apiTripUser('driver1', 'driver');
    $vehicle = apiTripVehicle($driver);

    $upcoming = apiTrip($requester, $vehicle, ['scheduled_date' => today()->addDay()->toDateString()]);
    $done = apiTrip($requester, $vehicle, ['scheduled_date' => today()->subDay()->toDateString(), 'status' => 'completed']);
    apiTrip($requester, $vehicle); // not on this one
    apiPassenger($upcoming, $employee);
    apiPassenger($done, $employee);

    Sanctum::actingAs($employee);

    $this->getJson('/api/v1/trips?scope=upcoming')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $upcoming->id)
        ->assertJsonPath('data.0.passenger_count', 1);

    $this->getJson('/api/v1/trips?scope=history')
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $done->id);
});

it('refuses the trip list to a user without a trip permission', function () {
    $nobody = User::factory()->create(['status' => 'active']);
    Sanctum::actingAs($nobody);

    $this->getJson('/api/v1/trips')->assertForbidden();
});

it('validates the list filters', function () {
    Sanctum::actingAs(apiTripUser('emp1', 'employee'));

    $this->getJson('/api/v1/trips?scope=tomorrow&per_page=500')
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['scope', 'per_page']);
});

it('shows a trip with passengers and the driver\'s actions', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver));
    apiPassenger($trip, $employee);

    Sanctum::actingAs($driver);

    $this->getJson("/api/v1/trips/{$trip->id}")
        ->assertOk()
        ->assertJsonPath('data.passengers.0.user.name', 'Emp1')
        ->assertJsonPath('data.passengers.0.status', 'pending')
        ->assertJsonPath('data.actions.can_start', true)
        ->assertJsonPath('data.actions.can_complete', false)
        ->assertJsonPath('data.actions.can_record_passengers', false)
        ->assertJsonPath('data.actions.my_passenger_id', null);
});

it('shows a passenger their own row and no driver actions', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    $row = apiPassenger($trip, $employee);

    Sanctum::actingAs($employee);

    $this->getJson("/api/v1/trips/{$trip->id}")
        ->assertOk()
        ->assertJsonPath('data.actions.can_start', false)
        ->assertJsonPath('data.actions.can_record_passengers', false)
        ->assertJsonPath('data.actions.my_passenger_id', $row->id)
        ->assertJsonPath('data.actions.can_check_in_self', true);
});

it('answers 404 for a trip the user is not on', function () {
    $driver = apiTripUser('driver1', 'driver');
    $trip = apiTrip(apiTripUser('emp1', 'employee'), apiTripVehicle($driver));

    Sanctum::actingAs(apiTripUser('emp2', 'employee'));

    $this->getJson("/api/v1/trips/{$trip->id}")->assertNotFound();
});

// --- Start and complete ------------------------------------------------------

it('lets the assigned driver start and complete a trip', function () {
    $driver = apiTripUser('driver1', 'driver');
    $trip = apiTrip(apiTripUser('emp1', 'employee'), apiTripVehicle($driver));

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/start", ['odometer_start' => 1200])
        ->assertOk()
        ->assertJsonPath('data.status', 'in_progress')
        ->assertJsonPath('data.actions.can_complete', true);

    $this->postJson("/api/v1/trips/{$trip->id}/complete", ['odometer_end' => 1250])
        ->assertOk()
        ->assertJsonPath('data.status', 'completed');
});

it('returns the rule\'s message as a 422 when a start is refused', function () {
    $driver = apiTripUser('driver1', 'driver');
    $trip = apiTrip(apiTripUser('emp1', 'employee'), apiTripVehicle($driver), ['status' => 'in_progress']);

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/start")
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Trip cannot be started in current status.');
});

it('refuses a start by a driver of another vehicle', function () {
    $trip = apiTrip(apiTripUser('emp1', 'employee'), apiTripVehicle(apiTripUser('driver1', 'driver')));

    Sanctum::actingAs(apiTripUser('driver2', 'driver'));

    $this->postJson("/api/v1/trips/{$trip->id}/start")->assertForbidden();
    expect($trip->fresh()->status)->toBe('approved');
});

it('returns validation errors for a bad odometer reading', function () {
    $driver = apiTripUser('driver1', 'driver');
    $trip = apiTrip(apiTripUser('emp1', 'employee'), apiTripVehicle($driver));

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/start", ['odometer_start' => 'abc'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('odometer_start');
});

// --- Passengers --------------------------------------------------------------

it('lets the driver check a passenger in from the app, recorded as mobile', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    $row = apiPassenger($trip, $employee);

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$row->id}/check-in", API_GPS + ['idempotency_key' => 'tap-1'])
        ->assertOk()
        ->assertJsonPath('data.status', 'boarded')
        ->assertJsonPath('event.event_type', 'check_in')
        ->assertJsonPath('event.idempotency_key', 'tap-1');

    expect(TripPassengerEvent::sole()->source)->toBe('mobile');
});

it('treats a retried check-in with the same key as success, not a second check-in', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    $row = apiPassenger($trip, $employee);
    $url = "/api/v1/trips/{$trip->id}/passengers/{$row->id}/check-in";

    Sanctum::actingAs($driver);

    $first = $this->postJson($url, API_GPS + ['idempotency_key' => 'tap-1'])->assertOk()->json('event.id');
    $this->postJson($url, API_GPS + ['idempotency_key' => 'tap-1'])
        ->assertOk()
        ->assertJsonPath('event.id', $first);

    // A new tap (new key) is still refused
    $this->postJson($url, API_GPS + ['idempotency_key' => 'tap-2'])
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Passenger has already checked in.');

    expect(TripPassengerEvent::count())->toBe(1);
});

it('refuses a check-in before the trip starts, with the reason', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver));
    $row = apiPassenger($trip, $employee);

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$row->id}/check-in", API_GPS)
        ->assertUnprocessable()
        ->assertJsonPath('message', 'Check-in opens when the trip starts.');
});

it('requires GPS for a check-in', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    $row = apiPassenger($trip, $employee);

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$row->id}/check-in")
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['latitude', 'longitude']);
});

it('lets a passenger check themselves in, but not someone else', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $colleague = apiTripUser('emp2', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    $mine = apiPassenger($trip, $employee);
    $theirs = apiPassenger($trip, $colleague);

    Sanctum::actingAs($employee);

    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$mine->id}/check-in", API_GPS)->assertOk();
    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$theirs->id}/check-in", API_GPS)->assertForbidden();
});

it('keeps no-show for drivers and staff', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    $row = apiPassenger($trip, $employee);

    Sanctum::actingAs($employee);
    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$row->id}/no-show")->assertForbidden();

    Sanctum::actingAs($driver);
    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$row->id}/no-show")
        ->assertOk()
        ->assertJsonPath('data.status', 'no_show');
});

it('answers 404 for a passenger that belongs to another trip', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $vehicle = apiTripVehicle($driver);
    $trip = apiTrip($employee, $vehicle, ['status' => 'in_progress']);
    $otherRow = apiPassenger(apiTrip($employee, $vehicle, ['status' => 'in_progress']), $employee);

    Sanctum::actingAs($driver);

    $this->postJson("/api/v1/trips/{$trip->id}/passengers/{$otherRow->id}/check-in", API_GPS)->assertNotFound();
});

// --- Vehicle position --------------------------------------------------------

it('returns the trip vehicle position in the same shape as the web', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $trip = apiTrip($employee, apiTripVehicle($driver), ['status' => 'in_progress']);
    apiPassenger($trip, $employee);

    Sanctum::actingAs($employee);

    // No tracker position received yet for this vehicle
    $this->getJson("/api/v1/trips/{$trip->id}/vehicle-location")
        ->assertOk()
        ->assertJsonPath('available', false)
        ->assertJsonPath('reason', 'no_position');
});

it('offers the vehicle map only to people on a trip that has started', function () {
    $driver = apiTripUser('driver1', 'driver');
    $employee = apiTripUser('emp1', 'employee');
    $requester = apiTripUser('emp2', 'employee');
    $trip = apiTrip($requester, apiTripVehicle($driver), ['status' => 'in_progress']);
    apiPassenger($trip, $employee);

    Sanctum::actingAs($employee);
    $this->getJson("/api/v1/trips/{$trip->id}")->assertJsonPath('data.actions.can_track_vehicle', true);

    Sanctum::actingAs($driver);
    $this->getJson("/api/v1/trips/{$trip->id}")->assertJsonPath('data.actions.can_track_vehicle', true);

    Sanctum::actingAs($requester);
    $this->getJson("/api/v1/trips/{$trip->id}")->assertJsonPath('data.actions.can_track_vehicle', false);

    $trip->update(['status' => 'assigned']);
    Sanctum::actingAs($employee);
    $this->getJson("/api/v1/trips/{$trip->id}")->assertJsonPath('data.actions.can_track_vehicle', false);
});

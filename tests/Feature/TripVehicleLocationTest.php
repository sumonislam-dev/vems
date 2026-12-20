<?php

use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\VehicleTracking\TripVehicleLocationService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function tripTrackingUser(string $username, bool $canTrack = true): User
{
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'track-trip-vehicle', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'view-all-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $user = User::create([
        'email_verified_at' => now(),
        'name' => 'Trip Tracking '.$username,
        'username' => $username,
        'email' => $username.'@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);

    $user->givePermissionTo(array_filter(['view-all-zones', $canTrack ? 'track-trip-vehicle' : null]));

    return $user;
}

/**
 * A trip starting at $startsIn minutes from now, with a vehicle that has a position.
 */
function tripWithTrackedVehicle(User $requester, int $startsInMinutes = 10, array $tripOverrides = [], bool $withPosition = true): Trip
{
    $vehicle = Vehicle::create([
        'brand' => 'Toyota', 'model' => 'Hiace',
        'registration_number' => 'TTV-'.uniqid(),
        'is_active' => true,
        'status' => 'available',
        'tracker_device_number' => 'T'.uniqid(),
    ]);

    if ($withPosition) {
        DB::table('vehicles')->where('id', $vehicle->id)->update([
            'last_latitude' => 23.81, 'last_longitude' => 90.41,
            'last_location_at' => now()->subMinute(), 'last_speed_kmh' => 30,
        ]);
    }

    $start = now()->addMinutes($startsInMinutes);

    return Trip::create(array_merge([
        'trip_number' => 'TTV-'.uniqid(),
        'requested_by' => $requester->id,
        'priority' => 'medium',
        'scheduled_date' => $start->format('Y-m-d'),
        'scheduled_start_time' => $start->format('H:i:s'),
        'scheduled_end_time' => $start->copy()->addHour()->format('H:i:s'),
        'status' => 'assigned',
        'vehicle_id' => $vehicle->id,
    ], $tripOverrides));
}

it('shows the current vehicle position to a passenger on the trip inside the window', function () {
    $passenger = tripTrackingUser('trip-passenger');
    $trip = tripWithTrackedVehicle(User::factory()->create(['user_type' => 'employee']));
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $passenger->id, 'status' => 'pending']);

    $this->actingAs($passenger)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertOk()
        ->assertJsonPath('available', true)
        ->assertJsonPath('position.latitude', 23.81)
        ->assertJsonPath('position.is_stale', false)
        ->assertJsonMissing(['trail']);
});

it('lets the requester see the vehicle on their own trip', function () {
    $requester = tripTrackingUser('trip-requester');
    $trip = tripWithTrackedVehicle($requester);

    $this->actingAs($requester)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertOk()
        ->assertJsonPath('available', true);
});

it('does not show the position before the 30-minute window opens', function () {
    $passenger = tripTrackingUser('trip-early');
    $trip = tripWithTrackedVehicle($passenger, startsInMinutes: 120);
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $passenger->id, 'status' => 'pending']);

    $this->actingAs($passenger)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertOk()
        ->assertJsonPath('available', false)
        ->assertJsonPath('reason', 'not_started_yet');
});

it('reports no vehicle when none is assigned to the trip', function () {
    $requester = tripTrackingUser('trip-novehicle');
    $trip = tripWithTrackedVehicle($requester, tripOverrides: ['vehicle_id' => null]);

    $this->actingAs($requester)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertOk()
        ->assertJsonPath('reason', 'no_vehicle');
});

it('reports the trip as closed once it is completed', function () {
    $requester = tripTrackingUser('trip-closed');
    $trip = tripWithTrackedVehicle($requester, tripOverrides: ['status' => 'completed']);

    $this->actingAs($requester)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertOk()
        ->assertJsonPath('reason', 'trip_closed');
});

it('reports no position when the vehicle has not reported yet', function () {
    $requester = tripTrackingUser('trip-nopos');
    $trip = tripWithTrackedVehicle($requester, withPosition: false);

    $this->actingAs($requester)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertOk()
        ->assertJsonPath('reason', 'no_position');
});

it('hides the trip from someone who is not on it', function () {
    $owner = User::factory()->create(['user_type' => 'employee']);
    $trip = tripWithTrackedVehicle($owner);
    $stranger = tripTrackingUser('trip-stranger');

    $this->actingAs($stranger)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertNotFound();
});

it('forbids the endpoint without track-trip-vehicle', function () {
    $requester = tripTrackingUser('trip-noperm', canTrack: false);
    $trip = tripWithTrackedVehicle($requester);

    $this->actingAs($requester)
        ->getJson(route('trips.vehicle-location', $trip))
        ->assertForbidden();
});

/*
 * TripVehicleLocationService is shared by the web controller and the mobile
 * API, so these call it directly, with no HTTP request, the way the API will.
 */

it('returns the trip vehicle position from the service, without an HTTP request', function () {
    $requester = tripTrackingUser('trip-service-1');
    $trip = tripWithTrackedVehicle($requester);

    $result = app(TripVehicleLocationService::class)->forUser($trip->id, $requester);

    expect($result['available'])->toBeTrue()
        ->and($result['position']['latitude'])->toBe(23.81)
        ->and($result['position']['is_stale'])->toBeFalse()
        ->and($result)->not->toHaveKey('trail');
});

it('hides a trip the user is not on from the service', function () {
    $requester = tripTrackingUser('trip-service-2');
    $stranger = tripTrackingUser('trip-service-3');
    $trip = tripWithTrackedVehicle($requester);

    expect(fn () => app(TripVehicleLocationService::class)->forUser($trip->id, $stranger))
        ->toThrow(ModelNotFoundException::class);
});

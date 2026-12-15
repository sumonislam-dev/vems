<?php

use App\Models\AttendanceRecord;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\VehicleTracking\VehicleLocationRecorder;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function todayBannerEmployee(array $permissions): User
{
    foreach ($permissions as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $employee = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $employee->givePermissionTo($permissions);

    return $employee;
}

function todayBannerTrip(array $attributes = []): Trip
{
    return Trip::create(array_merge([
        'trip_number' => 'TB-'.uniqid(),
        'requested_by' => User::factory()->create(['user_type' => 'employee'])->id,
        'priority' => 'medium',
        'scheduled_date' => today()->toDateString(),
        'scheduled_start_time' => '09:00:00',
        'scheduled_end_time' => '10:00:00',
        'status' => 'approved',
    ], $attributes));
}

it('lists today\'s trips in order and hides a finished trip once a later trip is listed', function () {
    $employee = todayBannerEmployee(['view-own-trips', 'view-all-zones', 'capture-own-trip-attendance']);

    $morning = todayBannerTrip(['scheduled_start_time' => '07:30:00', 'status' => 'completed']);
    TripPassenger::create(['trip_id' => $morning->id, 'user_id' => $employee->id, 'status' => 'completed']);

    $training = todayBannerTrip(['scheduled_start_time' => '11:00:00', 'status' => 'approved']);
    TripPassenger::create(['trip_id' => $training->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $dropoff = todayBannerTrip(['scheduled_start_time' => '17:00:00', 'status' => 'approved']);
    TripPassenger::create(['trip_id' => $dropoff->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('attendanceStatus.trips', 2)
        ->where('attendanceStatus.trips.0.trip_id', $training->id)
        ->where('attendanceStatus.trips.0.state', 'current')
        ->where('attendanceStatus.trips.0.action', null)
        ->where('attendanceStatus.trips.1.trip_id', $dropoff->id)
        ->where('attendanceStatus.trips.1.state', 'upcoming'));
});

it('keeps the last finished trip visible as done when nothing is left today', function () {
    $employee = todayBannerEmployee(['view-own-trips', 'view-all-zones', 'capture-own-trip-attendance']);

    $morning = todayBannerTrip(['scheduled_start_time' => '07:30:00', 'status' => 'completed']);
    TripPassenger::create(['trip_id' => $morning->id, 'user_id' => $employee->id, 'status' => 'completed']);

    $afternoon = todayBannerTrip(['scheduled_start_time' => '17:00:00', 'status' => 'completed']);
    TripPassenger::create(['trip_id' => $afternoon->id, 'user_id' => $employee->id, 'status' => 'completed']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->has('attendanceStatus.trips', 1)
        ->where('attendanceStatus.trips.0.trip_id', $afternoon->id)
        ->where('attendanceStatus.trips.0.state', 'done'));
});

it('lets a passenger check themselves in while the trip is in progress', function () {
    $employee = todayBannerEmployee(['view-own-trips', 'capture-own-trip-attendance']);
    $trip = todayBannerTrip(['status' => 'in_progress']);
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);
    AttendanceRecord::create(['user_id' => $employee->id, 'work_date' => today()->toDateString(), 'status' => 'checked_in']);

    $this->actingAs($employee)
        ->post(route('trips.passengers.check-in', ['trip' => $trip->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'self-1'])
        ->assertRedirect();

    expect($row->fresh()->status)->toBe('boarded');
});

it('does not let a passenger check in before the trip has started', function () {
    $employee = todayBannerEmployee(['view-own-trips', 'capture-own-trip-attendance']);
    $trip = todayBannerTrip(['status' => 'approved']);
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)
        ->post(route('trips.passengers.check-in', ['trip' => $trip->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])
        ->assertForbidden();

    expect($row->fresh()->status)->toBe('pending');
});

it('does not let a passenger check in someone else on the trip', function () {
    $employee = todayBannerEmployee(['view-own-trips', 'capture-own-trip-attendance']);
    $colleague = User::factory()->create(['user_type' => 'employee']);
    $trip = todayBannerTrip(['status' => 'in_progress']);
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $colleague->id, 'status' => 'pending']);

    $this->actingAs($employee)
        ->post(route('trips.passengers.check-in', ['trip' => $trip->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])
        ->assertForbidden();

    expect($row->fresh()->status)->toBe('pending');
});

it('tags vehicle positions with the trip that was running when they were recorded', function () {
    $vehicle = Vehicle::create([
        'brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'TAG-'.uniqid(),
        'is_active' => true, 'status' => 'available',
    ]);
    $trip = todayBannerTrip([
        'status' => 'in_progress',
        'vehicle_id' => $vehicle->id,
        'actual_start_time' => now()->subHour(),
    ]);

    app(VehicleLocationRecorder::class)->record($vehicle, [
        ['recorded_at' => now()->subHours(3), 'latitude' => 23.80, 'longitude' => 90.40, 'speed_kmh' => null, 'heading_degrees' => null],
        ['recorded_at' => now()->subMinutes(10), 'latitude' => 23.81, 'longitude' => 90.41, 'speed_kmh' => null, 'heading_degrees' => null],
    ], 'vendor_api', 'TAG-DEVICE');

    $tripIds = DB::table('vehicle_locations')
        ->where('vehicle_id', $vehicle->id)
        ->orderBy('recorded_at')
        ->pluck('trip_id')
        ->all();

    expect($tripIds)->toBe([null, $trip->id]);
});

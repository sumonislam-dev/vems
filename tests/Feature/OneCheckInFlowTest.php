<?php

use App\Models\AttendanceRecord;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\Vehicle;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

function oneCheckInUser(array $permissions): User
{
    foreach ($permissions as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $user->givePermissionTo($permissions);

    return $user;
}

function oneCheckInTrip(array $attributes = []): Trip
{
    return Trip::create(array_merge([
        'trip_number' => 'OC-'.uniqid(),
        'requested_by' => User::factory()->create(['user_type' => 'employee'])->id,
        'priority' => 'medium',
        'scheduled_date' => today()->toDateString(),
        'scheduled_start_time' => '09:00:00',
        'scheduled_end_time' => '10:00:00',
        'status' => 'in_progress',
        'trip_type' => 'Training',
    ], $attributes));
}

function oneCheckInDay(User $user, string $status): void
{
    AttendanceRecord::create(['user_id' => $user->id, 'work_date' => today()->toDateString(), 'status' => $status]);
}

it('a day check-in boards the employee on every trip running right now', function () {
    $employee = oneCheckInUser(['capture-own-attendance', 'view-own-trips']);
    $first = oneCheckInTrip(['scheduled_start_time' => '07:30:00', 'trip_type' => 'Pick-up']);
    $second = oneCheckInTrip(['scheduled_start_time' => '11:00:00', 'trip_type' => 'Inspection']);
    $firstRow = TripPassenger::create(['trip_id' => $first->id, 'user_id' => $employee->id, 'status' => 'pending']);
    $secondRow = TripPassenger::create(['trip_id' => $second->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->post('/attendance/check-in', ['idempotency_key' => 'day-in-1'])->assertRedirect();

    expect($firstRow->fresh()->status)->toBe('boarded');
    expect($secondRow->fresh()->status)->toBe('boarded');
});

it('a day check-out drops the employee from every trip still boarded', function () {
    $employee = oneCheckInUser(['capture-own-attendance', 'view-own-trips']);
    oneCheckInDay($employee, 'checked_in');
    $first = oneCheckInTrip();
    $second = oneCheckInTrip();
    $firstRow = TripPassenger::create(['trip_id' => $first->id, 'user_id' => $employee->id, 'status' => 'boarded']);
    $secondRow = TripPassenger::create(['trip_id' => $second->id, 'user_id' => $employee->id, 'status' => 'boarded']);

    $this->actingAs($employee)->post('/attendance/check-out', ['idempotency_key' => 'day-out-1'])->assertRedirect();

    expect($firstRow->fresh()->status)->toBe('completed');
    expect($secondRow->fresh()->status)->toBe('completed');
});

it('starting a trip boards passengers who are already checked in for the day, not the others', function () {
    $driver = oneCheckInUser(['check-in-trips', 'view-own-trips']);
    $vehicle = Vehicle::create([
        'brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'ST-'.uniqid(),
        'is_active' => true, 'status' => 'available', 'driver_id' => $driver->id,
    ]);
    $inOffice = User::factory()->create(['user_type' => 'employee']);
    $notInOffice = User::factory()->create(['user_type' => 'employee']);
    oneCheckInDay($inOffice, 'checked_in');

    $trip = oneCheckInTrip(['status' => 'approved', 'vehicle_id' => $vehicle->id]);
    $inRow = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $inOffice->id, 'status' => 'pending']);
    $outRow = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $notInOffice->id, 'status' => 'pending']);

    $this->actingAs($driver)->post(route('trips.start', $trip->id))->assertRedirect();

    expect($trip->fresh()->status)->toBe('in_progress');
    expect($inRow->fresh()->status)->toBe('boarded');
    expect($outRow->fresh()->status)->toBe('pending');
});

it('completing a trip drops the passengers still boarded on it', function () {
    $driver = oneCheckInUser(['check-in-trips', 'check-out-trips', 'view-own-trips']);
    $vehicle = Vehicle::create([
        'brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'CT-'.uniqid(),
        'is_active' => true, 'status' => 'available', 'driver_id' => $driver->id,
    ]);
    $passenger = User::factory()->create(['user_type' => 'employee']);
    $trip = oneCheckInTrip(['vehicle_id' => $vehicle->id]);
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $passenger->id, 'status' => 'boarded']);

    $this->actingAs($driver)->post(route('trips.complete', $trip->id))->assertRedirect();

    expect($trip->fresh()->status)->toBe('completed');
    expect($row->fresh()->status)->toBe('completed');
});

it('shows no trip action before the day is checked in', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-attendance']);
    $trip = oneCheckInTrip();
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attendanceStatus.trips.0.trip_id', $trip->id)
        ->where('attendanceStatus.trips.0.action', null));
});

it('shows no trip action after the day is checked out', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-attendance']);
    oneCheckInDay($employee, 'checked_out');
    $trip = oneCheckInTrip();
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'boarded']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attendanceStatus.trips.0.trip_id', $trip->id)
        ->where('attendanceStatus.trips.0.action', null));
});

it('reports the trip type from trip_type, not the old schedule_type', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-attendance']);
    oneCheckInDay($employee, 'checked_in');
    $trip = oneCheckInTrip(['trip_type' => 'Officials']);
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attendanceStatus.trips.0.trip_type', 'Officials')
        ->where('attendanceStatus.trips.0.action', 'check_in'));
});

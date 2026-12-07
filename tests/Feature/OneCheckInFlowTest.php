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

it('a day check-out drops the employee from every trip still boarded', function () {
    $employee = oneCheckInUser(['capture-own-attendance', 'view-own-trips']);
    oneCheckInDay($employee, 'checked_in');
    $first = oneCheckInTrip();
    $second = oneCheckInTrip();
    $firstRow = TripPassenger::create(['trip_id' => $first->id, 'user_id' => $employee->id, 'status' => 'boarded']);
    $secondRow = TripPassenger::create(['trip_id' => $second->id, 'user_id' => $employee->id, 'status' => 'boarded']);

    $this->actingAs($employee)->post('/attendance/check-out', ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'day-out-1'])->assertRedirect();

    expect($firstRow->fresh()->status)->toBe('completed');
    expect($secondRow->fresh()->status)->toBe('completed');
});

it('starting a trip boards nobody; each passenger checks in on the trip itself', function () {
    $driver = oneCheckInUser(['check-in-trips', 'view-own-trips']);
    $vehicle = Vehicle::create([
        'brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'ST-'.uniqid(),
        'is_active' => true, 'status' => 'available', 'driver_id' => $driver->id,
    ]);
    $passenger = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);

    $trip = oneCheckInTrip(['status' => 'approved', 'vehicle_id' => $vehicle->id]);
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $passenger->id, 'status' => 'pending']);

    $this->actingAs($driver)->post(route('trips.start', $trip->id))->assertRedirect();

    expect($trip->fresh()->status)->toBe('in_progress');
    expect($row->fresh()->status)->toBe('pending');

    $this->actingAs($passenger)
        ->post(route('trips.passengers.check-in', ['trip' => $trip->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])
        ->assertRedirect();

    expect($row->fresh()->status)->toBe('boarded');
    expect(AttendanceRecord::where('user_id', $passenger->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');
});

it('boarding a trip opens the day, and getting off the last trip closes it', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);
    $morning = oneCheckInTrip(['trip_type' => 'training']);
    $afternoon = oneCheckInTrip(['trip_type' => 'inspection']);
    $morningRow = TripPassenger::create(['trip_id' => $morning->id, 'user_id' => $employee->id, 'status' => 'pending']);
    $afternoonRow = TripPassenger::create(['trip_id' => $afternoon->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->post(route('trips.passengers.check-in', ['trip' => $morning->id, 'tripPassenger' => $morningRow->id]), ['latitude' => 23.8103, 'longitude' => 90.4125]);
    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');

    $this->actingAs($employee)->post(route('trips.passengers.check-out', ['trip' => $morning->id, 'tripPassenger' => $morningRow->id]), ['latitude' => 23.8103, 'longitude' => 90.4125]);
    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->value('status'))->toBe('checked_out');

    $this->actingAs($employee)->post(route('trips.passengers.check-in', ['trip' => $afternoon->id, 'tripPassenger' => $afternoonRow->id]), ['latitude' => 23.8103, 'longitude' => 90.4125]);
    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');
});

it('a pick-up or drop-off does not count as attendance', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);
    $pickup = oneCheckInTrip(['trip_type' => 'pick-up']);
    $row = TripPassenger::create(['trip_id' => $pickup->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->post(route('trips.passengers.check-in', ['trip' => $pickup->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])->assertRedirect();
    expect($row->fresh()->status)->toBe('boarded');
    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->exists())->toBeFalse();

    $this->actingAs($employee)->post(route('trips.passengers.check-out', ['trip' => $pickup->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])->assertRedirect();
    expect($row->fresh()->status)->toBe('completed');
});

it('getting off a pick-up does not close a day opened by a training trip', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);
    $pickup = oneCheckInTrip(['trip_type' => 'pick-up']);
    $training = oneCheckInTrip(['trip_type' => 'training']);
    $pickupRow = TripPassenger::create(['trip_id' => $pickup->id, 'user_id' => $employee->id, 'status' => 'boarded']);
    $trainingRow = TripPassenger::create(['trip_id' => $training->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->post(route('trips.passengers.check-in', ['trip' => $training->id, 'tripPassenger' => $trainingRow->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])->assertRedirect();
    $this->actingAs($employee)->post(route('trips.passengers.check-out', ['trip' => $pickup->id, 'tripPassenger' => $pickupRow->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])->assertRedirect();

    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');
});

it('keeps the day open while the employee is still on another trip', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);
    $first = oneCheckInTrip();
    $second = oneCheckInTrip();
    $firstRow = TripPassenger::create(['trip_id' => $first->id, 'user_id' => $employee->id, 'status' => 'boarded']);
    TripPassenger::create(['trip_id' => $second->id, 'user_id' => $employee->id, 'status' => 'boarded']);
    AttendanceRecord::create(['user_id' => $employee->id, 'work_date' => today()->toDateString(), 'status' => 'checked_in']);

    $this->actingAs($employee)->post(route('trips.passengers.check-out', ['trip' => $first->id, 'tripPassenger' => $firstRow->id]), ['latitude' => 23.8103, 'longitude' => 90.4125]);

    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');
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

it('offers check-in on a started trip even before any attendance exists that day', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-attendance']);
    $trip = oneCheckInTrip();
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attendanceStatus.trips.0.trip_id', $trip->id)
        ->where('attendanceStatus.trips.0.action', 'check_in'));
});

it('offers no check-in on a trip that has not started', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-attendance']);
    $trip = oneCheckInTrip(['status' => 'approved']);
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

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

it('only training, inspection, complaints and incident inspection trips count as attendance', function (string $type, bool $counts) {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);
    $trip = oneCheckInTrip(['trip_type' => $type]);
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->post(route('trips.passengers.check-in', ['trip' => $trip->id, 'tripPassenger' => $row->id]), ['latitude' => 23.8103, 'longitude' => 90.4125])->assertRedirect();

    expect($row->fresh()->status)->toBe('boarded');
    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->exists())->toBe($counts);
})->with([
    'training' => ['training', true],
    'inspection' => ['inspection', true],
    'complaints' => ['complaints', true],
    'incident inspection' => ['Incident Inspection', true],
    'pick-up' => ['pick-up', false],
    'drop-off' => ['drop-off', false],
    'officials' => ['officials', false],
    'CVV' => ['CVV', false],
    'assigned' => ['Assigned', false],
]);

it('the attendance page shows the same trip rows as the dashboard banner', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-attendance']);
    $trip = oneCheckInTrip();
    TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->get('/attendance')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('trips.0.trip_id', $trip->id)
        ->where('trips.0.action', 'check_in'));
});

it('refuses a trip check-in or check-out without location and records nothing', function () {
    $employee = oneCheckInUser(['view-own-trips', 'capture-own-trip-attendance']);
    $trip = oneCheckInTrip();
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)
        ->post(route('trips.passengers.check-in', ['trip' => $trip->id, 'tripPassenger' => $row->id]))
        ->assertSessionHasErrors(['latitude', 'longitude']);

    expect($row->fresh()->status)->toBe('pending');
    expect(AttendanceRecord::where('user_id', $employee->id)->exists())->toBeFalse();

    $row->update(['status' => 'boarded']);

    $this->actingAs($employee)
        ->post(route('trips.passengers.check-out', ['trip' => $trip->id, 'tripPassenger' => $row->id]))
        ->assertSessionHasErrors(['latitude', 'longitude']);

    expect($row->fresh()->status)->toBe('boarded');
});

it('refuses an attendance check-out without location and keeps the day open', function () {
    $employee = oneCheckInUser(['capture-own-attendance']);
    oneCheckInDay($employee, 'checked_in');

    $this->actingAs($employee)
        ->post('/attendance/check-out', ['idempotency_key' => 'no-gps-1'])
        ->assertSessionHasErrors(['latitude', 'longitude']);

    expect(AttendanceRecord::where('user_id', $employee->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');
});

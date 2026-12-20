<?php

use App\Exceptions\AttendanceActionException;
use App\Models\AttendanceRecord;
use App\Models\Factory;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\AttendanceService;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Symfony\Component\HttpKernel\Exception\HttpException;

beforeEach(function () {
    // Attendance events carry real GPS coordinates in these tests; stub
    // Nominatim so LocationResolver never makes a live network call here.
    Http::fake([
        '*nominatim.openstreetmap.org*' => Http::response(['display_name' => null], 200),
    ]);
});

function seedAttendanceOwnPermission(): void
{
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'capture-own-attendance', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'manage-attendance', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'view-attendance-reports', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
}

function makeAttendanceUser(string $suffix = '1'): User
{
    seedAttendanceOwnPermission();

    $user = User::create([
        'email_verified_at' => now(),
        'name' => "Attendance User {$suffix}",
        'username' => "attendance-user-{$suffix}",
        'email' => "attendance-user-{$suffix}@example.com",
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);

    $user->givePermissionTo('capture-own-attendance');

    return $user;
}

function makeInProgressTrip(string $suffix = '1'): Trip
{
    $requester = User::create([
        'email_verified_at' => now(),
        'name' => "Trip Requester {$suffix}",
        'username' => "trip-requester-att-{$suffix}",
        'email' => "trip-requester-att-{$suffix}@example.com",
        'user_type' => 'admin',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);

    return Trip::create([
        'trip_number' => "TRIP-ATT-{$suffix}",
        'requested_by' => $requester->id,
        'priority' => 'medium',
        'scheduled_date' => '2026-08-20',
        'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '09:00:00',
        'status' => 'in_progress',
    ]);
}

/**
 * The day opens when the employee boards a counted trip (training, inspection,
 * complaints, incident inspection). Tests use this instead of the office check-in.
 */
function openAttendanceDayFromTrip(User $user, ?Trip $trip = null): void
{
    $trip ??= Trip::create([
        'trip_number' => 'TRIP-DAY-'.uniqid(),
        'requested_by' => $user->id,
        'priority' => 'medium',
        'scheduled_date' => today()->toDateString(),
        'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '09:00:00',
        'status' => 'in_progress',
        'trip_type' => 'training',
    ]);

    $passenger = TripPassenger::firstOrCreate(['trip_id' => $trip->id, 'user_id' => $user->id], ['status' => 'pending']);
    $passenger->markAsBoarded(['event_time' => now(), 'source' => 'self_service', 'actor_user_id' => $user->id]);
}

it('opens the day with a check-in event when the employee boards a counted trip', function () {
    $user = makeAttendanceUser();

    openAttendanceDayFromTrip($user);

    $record = AttendanceRecord::where('user_id', $user->id)->first();

    expect($record)->not->toBeNull()
        ->and($record->status)->toBe('checked_in')
        ->and($record->check_in_at)->not->toBeNull();

    $this->assertDatabaseHas('attendance_events', [
        'attendance_record_id' => $record->id,
        'event_type' => 'check_in',
        'source' => 'self_service',
    ]);
});

it('refuses a check-in from the office, since the day opens from a counted trip', function () {
    $user = makeAttendanceUser();

    $response = $this->actingAs($user)->post('/attendance/check-in', ['idempotency_key' => 'a']);

    $response->assertRedirect();
    $response->assertSessionHas('error');
    expect(AttendanceRecord::where('user_id', $user->id)->exists())->toBeFalse();
});

it('replays an idempotency key without creating a second event', function () {
    $user = makeAttendanceUser();

    openAttendanceDayFromTrip($user);
    $this->actingAs($user)->post('/attendance/break-start', ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'break-key'])->assertRedirect();
    $this->actingAs($user)->post('/attendance/break-start', ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'break-key'])->assertRedirect();

    $record = AttendanceRecord::where('user_id', $user->id)->first();
    expect($record->events()->where('event_type', 'break_start')->count())->toBe(1);
});

it('rejects starting a break before checking in', function () {
    $user = makeAttendanceUser();

    $response = $this->actingAs($user)->post('/attendance/break-start', ['latitude' => 23.8103, 'longitude' => 90.4125]);

    $response->assertRedirect();
    $response->assertSessionHas('error');
    expect(AttendanceRecord::where('user_id', $user->id)->exists())->toBeFalse();
});

it('rejects ending a break that is not open', function () {
    $user = makeAttendanceUser();

    openAttendanceDayFromTrip($user);
    $response = $this->actingAs($user)->post('/attendance/break-end', ['latitude' => 23.8103, 'longitude' => 90.4125]);

    $response->assertSessionHas('error');
});

it('auto-closes a dangling break as a correction event on checkout', function () {
    $user = makeAttendanceUser();

    openAttendanceDayFromTrip($user);
    $this->actingAs($user)->post('/attendance/break-start', ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'bs'])->assertRedirect();
    $this->actingAs($user)->post('/attendance/check-out', ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'co'])->assertRedirect();

    $record = AttendanceRecord::where('user_id', $user->id)->first();

    expect($record->status)->toBe('checked_out')
        ->and($record->events()->where('event_type', 'correction')->count())->toBe(1)
        ->and($record->events()->where('event_type', 'break_end')->count())->toBe(0);
});

it('calculates gross, net and overtime minutes across a day with one break', function () {
    $user = makeAttendanceUser();
    $record = AttendanceRecord::create(['user_id' => $user->id, 'work_date' => '2026-08-20', 'status' => 'checked_out']);

    $record->checkIn(['event_time' => '2026-08-20 08:00:00']);
    $record->startBreak(['event_time' => '2026-08-20 13:00:00']);
    $record->endBreak(['event_time' => '2026-08-20 13:30:00']);
    $record->checkOut(['event_time' => '2026-08-20 17:00:00']);

    $record->refresh();

    expect($record->break_minutes)->toBe(30)
        ->and($record->gross_minutes)->toBe(540)
        ->and($record->net_minutes)->toBe(510)
        ->and($record->overtime_minutes)->toBe(30);
});

it('captures the factory and location name on checkout', function () {
    $user = makeAttendanceUser();
    $factory = Factory::create(['account_id' => 'ACC-ABC', 'name' => 'Factory ABC', 'status' => 'active']);

    openAttendanceDayFromTrip($user);
    $this->actingAs($user)->post('/attendance/check-out', ['latitude' => 23.8103, 'longitude' => 90.4125,
        'factory_id' => $factory->id,
        'location_name' => 'Factory ABC - Gate 2',
    ])->assertRedirect();

    $this->assertDatabaseHas('attendance_events', [
        'event_type' => 'check_out',
        'factory_id' => $factory->id,
        'location_name' => 'Factory ABC - Gate 2',
    ]);
});

it('flags an anomaly when checking out far from every known factory/stop with no factory chosen', function () {
    $user = makeAttendanceUser();
    Factory::create(['account_id' => 'ACC-GEO3', 'name' => 'Geo Factory Checkout', 'status' => 'active', 'latitude' => 23.8103, 'longitude' => 90.4125]);

    openAttendanceDayFromTrip($user);
    $this->actingAs($user)->post('/attendance/check-out', ['latitude' => 23.8103, 'longitude' => 90.4125,
        'idempotency_key' => 'co-geo-out',
        'latitude' => 24.5000,
        'longitude' => 91.8000,
    ])->assertRedirect();

    $record = AttendanceRecord::where('user_id', $user->id)->first();
    $event = $record->events()->where('event_type', 'check_out')->first();

    expect($record->has_anomaly)->toBeTrue()
        ->and($event->metadata['geofence_flag'] ?? null)->toBeTrue();
});

it('does not flag a checkout far from every known factory/stop when the user manually picked a factory', function () {
    $user = makeAttendanceUser();
    $factory = Factory::create(['account_id' => 'ACC-GEO4', 'name' => 'Geo Factory Manual', 'status' => 'active', 'latitude' => 23.8103, 'longitude' => 90.4125]);

    openAttendanceDayFromTrip($user);
    $this->actingAs($user)->post('/attendance/check-out', ['latitude' => 23.8103, 'longitude' => 90.4125,
        'idempotency_key' => 'co-geo-out2',
        'latitude' => 24.5000,
        'longitude' => 91.8000,
        'factory_id' => $factory->id,
    ])->assertRedirect();

    $record = AttendanceRecord::where('user_id', $user->id)->first();

    expect($record->has_anomaly)->toBeFalse();
});

it('fans out check-out to a pending trip drop-off', function () {
    $user = makeAttendanceUser();
    $trip = makeInProgressTrip('3');
    $tripPassenger = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $user->id, 'status' => 'boarded']);

    openAttendanceDayFromTrip($user);
    $this->actingAs($user)->post('/attendance/check-out', ['latitude' => 23.8103, 'longitude' => 90.4125, 'latitude' => 23.8103, 'longitude' => 90.4125])->assertRedirect();

    $tripPassenger->refresh();
    expect($tripPassenger->status)->toBe('completed');
});

it('denies attendance actions for a user without capture-own-attendance permission', function () {
    seedAttendanceOwnPermission();

    $user = User::create([
        'email_verified_at' => now(),
        'name' => 'No Permission User',
        'username' => 'no-permission-attendance',
        'email' => 'no-permission-attendance@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);

    $response = $this->actingAs($user)->post('/attendance/check-in', []);

    $response->assertForbidden();
});

it('voids and supersedes an event on correction, keeping both in the trail', function () {
    $hr = makeAttendanceUser('hr');
    $hr->givePermissionTo('manage-attendance');

    $employee = makeAttendanceUser('emp');
    $record = AttendanceRecord::create(['user_id' => $employee->id, 'work_date' => '2026-08-20', 'status' => 'checked_out']);
    $event = $record->checkIn(['event_time' => '2026-08-20 08:05:00']);

    $response = $this->actingAs($hr)->post("/attendance/events/{$event->id}/correct", [
        'event_type' => 'check_in',
        'event_time' => '2026-08-20 08:00:00',
        'void_reason' => 'Corrected delayed sync timestamp',
    ]);

    $response->assertRedirect();

    $event->refresh();
    $record->refresh();
    $replacement = $record->events()->latest('id')->first();

    expect($event->is_valid)->toBeFalse()
        ->and($event->superseded_by_event_id)->toBe($replacement->id)
        ->and($record->has_anomaly)->toBeTrue()
        ->and($record->check_in_at?->format('Y-m-d H:i:s'))->toBe('2026-08-20 08:00:00');
});

it('filters the attendance reports list to a single user via user_id', function () {
    $viewer = makeAttendanceUser('viewer');
    $viewer->givePermissionTo('view-attendance-reports');

    $userOne = makeAttendanceUser('one');
    $userTwo = makeAttendanceUser('two');

    AttendanceRecord::create(['user_id' => $userOne->id, 'work_date' => '2026-08-20', 'status' => 'checked_out']);
    AttendanceRecord::create(['user_id' => $userTwo->id, 'work_date' => '2026-08-20', 'status' => 'checked_out']);

    $response = $this->actingAs($viewer)->get('/attendance/reports?user_id='.$userOne->id);

    $response->assertOk();
    $response->assertInertia(fn ($page) => $page
        ->component('attendance/reports')
        ->where('records.data.0.user.id', $userOne->id)
        ->where('records.total', 1)
    );
});

it('shows the trip driver and check-in source in the report and export, and filters by source', function () {
    Permission::firstOrCreate(['name' => 'export-attendance-reports', 'guard_name' => 'web']);
    $viewer = makeAttendanceUser('report-viewer');
    $viewer->givePermissionTo(['view-attendance-reports', 'export-attendance-reports']);

    $driver = makeAttendanceUser('report-driver');
    $driver->update(['user_type' => 'driver', 'name' => 'Rahim Driver']);
    $vehicle = Vehicle::create(['brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'ATT-1', 'driver_id' => $driver->id]);
    $trip = makeInProgressTrip('report');
    $trip->update(['vehicle_id' => $vehicle->id, 'trip_type' => 'training']);

    $user = makeAttendanceUser('report-rider');
    openAttendanceDayFromTrip($user, $trip);

    $this->actingAs($viewer)->get('/attendance/reports')->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('records.data.0.trip_passenger_event.trip.driver.name', 'Rahim Driver')
            ->where('records.data.0.source', 'self_service'));

    $this->actingAs($viewer)->get('/attendance/reports?source=self_service')
        ->assertInertia(fn ($page) => $page->where('records.total', 1));
    $this->actingAs($viewer)->get('/attendance/reports?source=manual')
        ->assertInertia(fn ($page) => $page->where('records.total', 0));

    $csv = $this->actingAs($viewer)->get('/attendance/reports/export?format=csv')->assertOk()->streamedContent();
    expect($csv)->toContain('Rahim Driver')->toContain('self_service');
    $this->actingAs($viewer)->get('/attendance/reports/export?format=excel')->assertOk()->assertDownload();
    $this->actingAs($viewer)->get('/attendance/reports/export?format=pdf')->assertOk()->assertHeader('content-type', 'application/pdf');
});

it('refuses a break start without location', function () {
    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    Permission::firstOrCreate(['name' => 'capture-own-attendance', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    $user->givePermissionTo('capture-own-attendance');
    AttendanceRecord::create(['user_id' => $user->id, 'work_date' => today()->toDateString(), 'status' => 'checked_in']);

    $this->actingAs($user)
        ->post('/attendance/break-start', ['idempotency_key' => 'no-gps-break'])
        ->assertSessionHasErrors(['latitude', 'longitude']);

    expect(AttendanceRecord::where('user_id', $user->id)->whereDate('work_date', today())->value('status'))->toBe('checked_in');
});

it('the attendance service starts and ends a break on the open day', function () {
    $user = makeAttendanceUser('svc-break');
    openAttendanceDayFromTrip($user);
    $service = app(AttendanceService::class);

    $start = $service->startBreak($user, ['latitude' => 23.8103, 'longitude' => 90.4125]);
    expect($start->event_type)->toBe('break_start')
        ->and($service->todaysRecord($user)->status)->toBe('on_break');

    $end = $service->endBreak($user, ['latitude' => 23.8103, 'longitude' => 90.4125]);
    expect($end->event_type)->toBe('break_end')
        ->and($service->todaysRecord($user)->status)->toBe('checked_in');
});

it('the attendance service refuses a break or check-out before the day opens', function () {
    $user = makeAttendanceUser('svc-closed');
    $service = app(AttendanceService::class);
    $gps = ['latitude' => 23.8103, 'longitude' => 90.4125];

    expect(fn () => $service->startBreak($user, $gps))->toThrow(AttendanceActionException::class, 'You must be checked in before starting a break.');
    expect(fn () => $service->endBreak($user, $gps))->toThrow(AttendanceActionException::class, 'You must be checked in before ending a break.');
    expect(fn () => $service->checkOut($user, $gps))->toThrow(AttendanceActionException::class, 'You must be checked in before checking out.');
});

it('the attendance service check-out closes the day and leaves running trips', function () {
    $user = makeAttendanceUser('svc-out');
    $trip = makeInProgressTrip('svc-out');
    $row = TripPassenger::create(['trip_id' => $trip->id, 'user_id' => $user->id, 'status' => 'boarded']);
    openAttendanceDayFromTrip($user);

    $event = app(AttendanceService::class)->checkOut($user, ['latitude' => 23.8103, 'longitude' => 90.4125], ['ip_address' => '10.0.0.5']);

    expect($event->event_type)->toBe('check_out')
        ->and($event->ip_address)->toBe('10.0.0.5')
        ->and($event->related_trip_passenger_event_id)->not->toBeNull()
        ->and($row->fresh()->status)->toBe('completed')
        ->and(AttendanceRecord::where('user_id', $user->id)->value('status'))->toBe('checked_out');
});

it('the attendance service returns the original check-out when the idempotency key is repeated', function () {
    $user = makeAttendanceUser('svc-retry');
    openAttendanceDayFromTrip($user);
    $service = app(AttendanceService::class);
    $input = ['latitude' => 23.8103, 'longitude' => 90.4125, 'idempotency_key' => 'day-out-retry'];

    $first = $service->checkOut($user, $input);
    $again = $service->checkOut($user, $input);

    expect($again->id)->toBe($first->id)
        ->and(AttendanceRecord::where('user_id', $user->id)->first()->events()->where('event_type', 'check_out')->count())->toBe(1);
});

it('the attendance service refuses a user without capture-own-attendance', function () {
    seedAttendanceOwnPermission();
    $user = User::factory()->create(['user_type' => 'employee']);

    expect(fn () => app(AttendanceService::class)->startBreak($user, ['latitude' => 23.8103, 'longitude' => 90.4125]))
        ->toThrow(HttpException::class);
});

it('the attendance service reports today\'s status with the trip rows', function () {
    $user = makeAttendanceUser('svc-status');
    $service = app(AttendanceService::class);

    expect($service->todayStatus($user))->toMatchArray(['status' => 'not_checked_in', 'trips' => []]);

    openAttendanceDayFromTrip($user);
    $status = $service->todayStatus($user);

    expect($status['status'])->toBe('checked_in')
        ->and($status['check_in_at'])->not->toBeNull()
        ->and($status['trips'])->toHaveCount(1);
});

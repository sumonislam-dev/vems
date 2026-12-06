<?php

use App\Models\AttendanceRecord;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\User;
use App\Models\Vehicle;
use Inertia\Testing\AssertableInertia;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

it('shows an in-progress trip today on the employee dashboard even when older open trips exist', function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'view-own-trips', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'view-all-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $employee = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $employee->givePermissionTo(['view-own-trips', 'view-all-zones']);
    $vehicle = Vehicle::create(['brand' => 'BMW', 'model' => '5', 'registration_number' => 'ORD-'.uniqid(), 'is_active' => true, 'status' => 'available']);
    $requester = User::factory()->create(['user_type' => 'employee']);

    // Six older trips still open (like the sample data), then one running today
    for ($i = 1; $i <= 6; $i++) {
        $old = Trip::create(['trip_number' => 'OLD-'.$i.'-'.uniqid(), 'requested_by' => $requester->id, 'priority' => 'medium',
            'scheduled_date' => now()->subDays(60 + $i)->toDateString(), 'scheduled_start_time' => '09:00:00',
            'scheduled_end_time' => '10:00:00', 'status' => 'pending']);
        TripPassenger::create(['trip_id' => $old->id, 'user_id' => $employee->id, 'status' => 'pending']);
    }
    $today = Trip::create(['trip_number' => 'TODAY-'.uniqid(), 'requested_by' => $requester->id, 'priority' => 'medium',
        'scheduled_date' => today()->toDateString(), 'scheduled_start_time' => '13:10:00',
        'scheduled_end_time' => '16:10:00', 'status' => 'in_progress', 'vehicle_id' => $vehicle->id]);
    TripPassenger::create(['trip_id' => $today->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('myTrips.upcoming.0.id', $today->id));
});

it('names today\'s in-progress trip in the attendance banner, not an older one still marked in progress', function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'view-own-trips', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'view-all-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $employee = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $employee->givePermissionTo(['view-own-trips', 'view-all-zones']);
    $requester = User::factory()->create(['user_type' => 'employee']);

    $oldRunning = Trip::create(['trip_number' => 'OLD-RUN-'.uniqid(), 'requested_by' => $requester->id, 'priority' => 'medium',
        'scheduled_date' => now()->subDays(8)->toDateString(), 'scheduled_start_time' => '09:00:00',
        'scheduled_end_time' => '10:00:00', 'status' => 'in_progress']);
    TripPassenger::create(['trip_id' => $oldRunning->id, 'user_id' => $employee->id, 'status' => 'pending']);

    $todayRunning = Trip::create(['trip_number' => 'TODAY-RUN-'.uniqid(), 'requested_by' => $requester->id, 'priority' => 'medium',
        'scheduled_date' => today()->toDateString(), 'scheduled_start_time' => '13:10:00',
        'scheduled_end_time' => '16:10:00', 'status' => 'in_progress']);
    TripPassenger::create(['trip_id' => $todayRunning->id, 'user_id' => $employee->id, 'status' => 'pending']);
    AttendanceRecord::create(['user_id' => $employee->id, 'work_date' => today()->toDateString(), 'status' => 'checked_in']);

    $this->actingAs($employee)->get('/dashboard')->assertInertia(fn (AssertableInertia $page) => $page
        ->where('attendanceStatus.trips.0.trip_id', $todayRunning->id)
        ->where('attendanceStatus.trips.0.action', 'check_in')
        ->where('attendanceStatus.trips.0.state', 'current'));
});

<?php

use App\Models\Department;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
 * Trip requests from the mobile app, with the real roles from
 * RolePermissionSeeder.
 */

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();
});

function apiRequestUser(string $username, string $role, array $attributes = []): User
{
    return User::create(array_merge([
        'email_verified_at' => now(),
        'name' => ucfirst($username),
        'username' => $username,
        'email' => $username.'@example.com',
        'employee_id' => 'E-'.$username,
        'user_type' => $role === 'driver' ? 'driver' : 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ], $attributes))->assignRole($role);
}

function apiTripRequest(array $overrides = []): array
{
    return array_merge([
        'trip_type' => 'training',
        'priority' => 'medium',
        'scheduled_date' => today()->addDay()->toDateString(),
        'scheduled_start_time' => '09:00',
        'scheduled_end_time' => '12:00',
        'start_location' => 'Head office',
        'end_location' => 'Factory A',
    ], $overrides);
}

// --- Options ----------------------------------------------------------------------

it('gives an employee the request form choices, without vehicles', function () {
    $department = Department::create(['name' => 'Inspection', 'code' => 'INS']);
    Department::create(['name' => 'Closed', 'code' => 'CLS', 'is_active' => false]);
    Sanctum::actingAs(apiRequestUser('emp1', 'employee', ['department_id' => $department->id]));

    $response = $this->getJson('/api/v1/trips/options')
        ->assertOk()
        ->assertJsonPath('data.default_department_id', $department->id)
        ->assertJsonPath('data.can_assign_vehicle', false)
        ->assertJsonPath('data.vehicles', [])
        ->assertJsonCount(1, 'data.departments')
        ->assertJsonPath('data.departments.0.name', 'Inspection')
        ->assertJsonPath('data.priorities.0', ['value' => 'low', 'label' => 'Low'])
        ->assertJsonStructure(['data' => ['trip_types', 'routes', 'factories', 'logistics', 'user_groups']]);

    $types = collect($response->json('data.trip_types'))->keyBy('value');
    expect($types)->toHaveCount(9)
        ->and($types['training'])->toBe(['value' => 'training', 'label' => 'Training', 'counts_attendance' => true])
        ->and($types['pick-up']['counts_attendance'])->toBeFalse();
});

it('lists vehicles for a user who assigns them', function () {
    $driver = apiRequestUser('driver1', 'driver');
    $vehicle = Vehicle::create(['brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'DHK-1', 'driver_id' => $driver->id, 'is_active' => true]);
    Sanctum::actingAs(apiRequestUser('manager1', 'transport-manager'));

    $this->getJson('/api/v1/trips/options')
        ->assertOk()
        ->assertJsonPath('data.can_assign_vehicle', true)
        ->assertJsonPath('data.vehicles.0.id', $vehicle->id)
        ->assertJsonPath('data.vehicles.0.name', 'Toyota Hiace')
        ->assertJsonPath('data.vehicles.0.driver.name', 'Driver1');
});

it('searches active employees to add as passengers', function () {
    apiRequestUser('rahim', 'employee', ['name' => 'Rahim Uddin', 'employee_id' => 'E-1001']);
    apiRequestUser('karim', 'employee', ['name' => 'Karim Ali', 'employee_id' => 'E-2002']);
    apiRequestUser('gone', 'employee', ['name' => 'Rahim Gone', 'status' => 'inactive']);
    Sanctum::actingAs(apiRequestUser('emp1', 'employee'));

    $this->getJson('/api/v1/trips/options/passengers?search=rahim')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.name', 'Rahim Uddin')
        ->assertJsonPath('data.0.employee_id', 'E-1001');

    $this->getJson('/api/v1/trips/options/passengers?search=E-2002')
        ->assertOk()
        ->assertJsonPath('data.0.name', 'Karim Ali');

    $this->getJson('/api/v1/trips/options/passengers?limit=500')
        ->assertStatus(422)
        ->assertJsonValidationErrors(['limit']);
});

// --- Request ----------------------------------------------------------------------

it('saves an employee\'s request as pending, without a vehicle, and notifies the department head', function () {
    $head = apiRequestUser('head1', 'department-head');
    $department = Department::create(['name' => 'Inspection', 'code' => 'INS', 'head_id' => $head->id]);
    $employee = apiRequestUser('emp1', 'employee', ['department_id' => $department->id]);
    $colleague = apiRequestUser('emp2', 'employee');
    $driver = apiRequestUser('driver1', 'driver');
    $vehicle = Vehicle::create(['brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'DHK-1', 'driver_id' => $driver->id, 'is_active' => true]);
    Sanctum::actingAs($employee);

    $response = $this->postJson('/api/v1/trips', apiTripRequest([
        'department_id' => $department->id,
        'vehicle_id' => $vehicle->id,
        'passengers' => [['user_id' => $employee->id], ['user_id' => $colleague->id]],
    ]))
        ->assertCreated()
        ->assertJsonPath('data.status', 'pending')
        ->assertJsonPath('data.trip_type', 'training')
        ->assertJsonPath('data.scheduled_start_time', '09:00')
        ->assertJsonPath('data.vehicle', null)
        ->assertJsonPath('data.department.id', $department->id)
        ->assertJsonCount(2, 'data.passengers');

    $trip = Trip::findOrFail($response->json('data.id'));
    expect($trip->requested_by)->toBe($employee->id)
        ->and($trip->vehicle_id)->toBeNull()
        ->and($trip->schedule_type)->toBe('training')
        ->and($head->fresh()->notifications->pluck('data.message')->join(' '))->toContain("New trip request {$trip->trip_number}");

    // The requester can open it afterwards
    $this->getJson("/api/v1/trips/{$trip->id}")->assertOk();
});

it('keeps the vehicle when a transport manager requests a trip', function () {
    $driver = apiRequestUser('driver1', 'driver');
    $vehicle = Vehicle::create(['brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'DHK-1', 'driver_id' => $driver->id, 'is_active' => true]);
    Sanctum::actingAs(apiRequestUser('manager1', 'transport-manager'));

    $this->postJson('/api/v1/trips', apiTripRequest(['vehicle_id' => $vehicle->id]))
        ->assertCreated()
        ->assertJsonPath('data.vehicle.id', $vehicle->id);
});

it('refuses a recurring request from the app', function () {
    Sanctum::actingAs(apiRequestUser('emp1', 'employee'));

    $this->postJson('/api/v1/trips', apiTripRequest([
        'is_recurring' => true,
        'recurring_start_date' => today()->addDay()->toDateString(),
        'recurring_end_date' => today()->addDays(5)->toDateString(),
    ]))
        ->assertStatus(422)
        ->assertJsonPath('errors.is_recurring.0', 'Recurring trips cannot be requested from the app yet. Use the website.');

    expect(Trip::count())->toBe(0);
});

it('returns the form errors for an incomplete request', function () {
    Sanctum::actingAs(apiRequestUser('emp1', 'employee'));

    $this->postJson('/api/v1/trips', ['scheduled_start_time' => '10:00', 'scheduled_end_time' => '09:00'])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['trip_type', 'priority', 'scheduled_date', 'scheduled_end_time']);
});

it('refuses trip requests to a user without create-trips', function () {
    Sanctum::actingAs(apiRequestUser('driver1', 'driver'));

    $this->getJson('/api/v1/trips/options')->assertForbidden();
    $this->getJson('/api/v1/trips/options/passengers')->assertForbidden();
    $this->postJson('/api/v1/trips', apiTripRequest())->assertForbidden();

    expect(Trip::count())->toBe(0);
});

<?php

use App\Models\Department;
use App\Models\Trip;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
 * Trip approvals from the mobile app, with the real roles from
 * RolePermissionSeeder: department heads decide on their own departments'
 * trips, transport managers on all of them.
 */

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();
});

function apiApprovalUser(string $username, string $role): User
{
    return User::create([
        'email_verified_at' => now(),
        'name' => ucfirst($username),
        'username' => $username,
        'email' => $username.'@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ])->assignRole($role);
}

function apiApprovalTrip(User $requester, ?Department $department, array $overrides = []): Trip
{
    return Trip::create(array_merge([
        'trip_number' => 'TRP-'.uniqid(),
        'requested_by' => $requester->id,
        'department_id' => $department?->id,
        'priority' => 'medium',
        'scheduled_date' => today()->addDay()->toDateString(),
        'scheduled_start_time' => '09:00:00',
        'scheduled_end_time' => '12:00:00',
        'status' => 'pending',
        'trip_type' => 'training',
    ], $overrides));
}

// --- Pending list -----------------------------------------------------------------

it('lists a department head only the pending trips of the departments they head, soonest first', function () {
    $head = apiApprovalUser('head1', 'department-head');
    $mine = Department::create(['name' => 'Inspection', 'code' => 'INS', 'head_id' => $head->id]);
    $other = Department::create(['name' => 'Training', 'code' => 'TRN']);
    $employee = apiApprovalUser('emp1', 'employee');
    $later = apiApprovalTrip($employee, $mine, ['scheduled_date' => today()->addDays(3)->toDateString()]);
    $sooner = apiApprovalTrip($employee, $mine);
    apiApprovalTrip($employee, $mine, ['status' => 'approved']);
    apiApprovalTrip($employee, $other);
    apiApprovalTrip($employee, null);
    Sanctum::actingAs($head);

    $this->getJson('/api/v1/approvals')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $sooner->id)
        ->assertJsonPath('data.0.requester.name', 'Emp1')
        ->assertJsonPath('data.0.department.name', 'Inspection')
        ->assertJsonPath('data.1.id', $later->id)
        ->assertJsonStructure(['data', 'links', 'meta']);
});

it('lists every pending trip to a transport manager', function () {
    $employee = apiApprovalUser('emp1', 'employee');
    apiApprovalTrip($employee, Department::create(['name' => 'Inspection', 'code' => 'INS']));
    apiApprovalTrip($employee, null);
    Sanctum::actingAs(apiApprovalUser('manager1', 'transport-manager'));

    $this->getJson('/api/v1/approvals')->assertOk()->assertJsonCount(2, 'data');
});

it('refuses the approvals list to an employee', function () {
    Sanctum::actingAs(apiApprovalUser('emp1', 'employee'));

    $this->getJson('/api/v1/approvals')->assertForbidden();
});

// --- Approve and reject -----------------------------------------------------------

it('lets a department head approve their department\'s trip and tells the requester', function () {
    $head = apiApprovalUser('head1', 'department-head');
    $department = Department::create(['name' => 'Inspection', 'code' => 'INS', 'head_id' => $head->id]);
    $employee = apiApprovalUser('emp1', 'employee');
    $trip = apiApprovalTrip($employee, $department);
    Sanctum::actingAs($head);

    $this->getJson("/api/v1/trips/{$trip->id}")
        ->assertOk()
        ->assertJsonPath('data.actions.can_approve', true)
        ->assertJsonPath('data.actions.can_reject', true);

    $this->postJson("/api/v1/trips/{$trip->id}/approve")
        ->assertOk()
        ->assertJsonPath('data.status', 'approved')
        ->assertJsonPath('data.actions.can_approve', false);

    expect($trip->fresh()->approved_by)->toBe($head->id)
        ->and($employee->fresh()->notifications->pluck('data.message')->join(' '))->toContain("Your trip {$trip->trip_number} was approved.");
});

it('refuses a department head another department\'s trip', function () {
    $head = apiApprovalUser('head1', 'department-head');
    Department::create(['name' => 'Inspection', 'code' => 'INS', 'head_id' => $head->id]);
    $trip = apiApprovalTrip(apiApprovalUser('emp1', 'employee'), Department::create(['name' => 'Training', 'code' => 'TRN']));
    Sanctum::actingAs($head);

    $this->postJson("/api/v1/trips/{$trip->id}/approve")->assertForbidden();
    $this->postJson("/api/v1/trips/{$trip->id}/reject", ['rejection_reason' => 'No'])->assertForbidden();

    expect($trip->fresh()->status)->toBe('pending');
});

it('rejects with a reason the requester is told about', function () {
    $head = apiApprovalUser('head1', 'department-head');
    $department = Department::create(['name' => 'Inspection', 'code' => 'INS', 'head_id' => $head->id]);
    $employee = apiApprovalUser('emp1', 'employee');
    $trip = apiApprovalTrip($employee, $department);
    Sanctum::actingAs($head);

    $this->postJson("/api/v1/trips/{$trip->id}/reject")
        ->assertStatus(422)
        ->assertJsonValidationErrors(['rejection_reason']);

    $this->postJson("/api/v1/trips/{$trip->id}/reject", ['rejection_reason' => 'Use the shared shuttle.'])
        ->assertOk()
        ->assertJsonPath('data.status', 'rejected')
        ->assertJsonPath('data.rejection_reason', 'Use the shared shuttle.');

    expect($trip->fresh()->rejection_reason)->toBe('Use the shared shuttle.')
        ->and($employee->fresh()->notifications->pluck('data.message')->join(' '))->toContain("Your trip {$trip->trip_number} was rejected.");
});

it('refuses to approve a trip that is no longer pending', function () {
    $trip = apiApprovalTrip(apiApprovalUser('emp1', 'employee'), null, ['status' => 'approved']);
    Sanctum::actingAs(apiApprovalUser('manager1', 'transport-manager'));

    $this->postJson("/api/v1/trips/{$trip->id}/approve")
        ->assertStatus(422)
        ->assertJsonPath('message', 'Trip cannot be approved in current status.');
});

it('does not offer approve or reject to the requester', function () {
    $employee = apiApprovalUser('emp1', 'employee');
    $trip = apiApprovalTrip($employee, null);
    Sanctum::actingAs($employee);

    $this->getJson("/api/v1/trips/{$trip->id}")
        ->assertOk()
        ->assertJsonPath('data.actions.can_approve', false)
        ->assertJsonPath('data.actions.can_reject', false);

    $this->postJson("/api/v1/trips/{$trip->id}/approve")->assertForbidden();
});

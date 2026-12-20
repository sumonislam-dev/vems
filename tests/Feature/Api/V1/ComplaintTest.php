<?php

use App\Models\Trip;
use App\Models\TripFeedback;
use App\Models\TripPassenger;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;

/*
 * Complaints and feedback from the mobile app, with the real roles from
 * RolePermissionSeeder.
 */

beforeEach(function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    (new RolePermissionSeeder)->run();
});

function apiComplaintUser(string $username, string $role): User
{
    return User::create([
        'email_verified_at' => now(),
        'name' => ucfirst($username),
        'username' => $username,
        'email' => $username.'@example.com',
        'user_type' => $role === 'driver' ? 'driver' : 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ])->assignRole($role);
}

function apiComplaintTrip(User $requester, array $overrides = []): Trip
{
    return Trip::create(array_merge([
        'trip_number' => 'TRP-'.uniqid(),
        'requested_by' => $requester->id,
        'priority' => 'medium',
        'scheduled_date' => today()->subDay()->toDateString(),
        'scheduled_start_time' => '08:00:00',
        'scheduled_end_time' => '09:00:00',
        'status' => 'completed',
        'trip_type' => 'training',
    ], $overrides));
}

function apiComplaint(Trip $trip, User $submitter, array $overrides = []): TripFeedback
{
    return TripFeedback::create(array_merge([
        'trip_id' => $trip->id,
        'submitted_by' => $submitter->id,
        'type' => 'complaint',
        'category' => 'punctuality',
        'subject' => 'Late',
        'description' => 'The vehicle was late.',
        'priority' => 'low',
        'status' => 'open',
    ], $overrides));
}

function apiComplaintInput(Trip $trip, array $overrides = []): array
{
    return array_merge([
        'trip_id' => $trip->id,
        'type' => 'complaint',
        'category' => 'vehicle_condition',
        'subject' => 'Broken seat belt',
        'description' => 'The seat belt in row 2 does not lock.',
        'vehicle_rating' => 2,
    ], $overrides);
}

// --- Options ----------------------------------------------------------------------

it('offers the user\'s own trips from the last 60 days to complain about', function () {
    $employee = apiComplaintUser('emp1', 'employee');
    $other = apiComplaintUser('emp2', 'employee');
    $requested = apiComplaintTrip($employee);
    $rode = apiComplaintTrip($other, ['scheduled_date' => today()->subDays(3)->toDateString()]);
    TripPassenger::create(['trip_id' => $rode->id, 'user_id' => $employee->id, 'status' => 'completed']);
    apiComplaintTrip($other);                                                                   // not theirs
    apiComplaintTrip($employee, ['scheduled_date' => today()->subDays(90)->toDateString()]);    // too old
    apiComplaintTrip($employee, ['scheduled_date' => today()->addDay()->toDateString(), 'status' => 'approved']); // not yet
    Sanctum::actingAs($employee);

    $this->getJson('/api/v1/complaints/options')
        ->assertOk()
        ->assertJsonPath('data.types.1', ['value' => 'complaint', 'label' => 'Complaint'])
        ->assertJsonPath('data.categories.0', ['value' => 'driver_behavior', 'label' => 'Driver Behavior'])
        ->assertJsonCount(2, 'data.trips')
        ->assertJsonPath('data.trips.0.id', $requested->id)
        ->assertJsonPath('data.trips.1.id', $rode->id);
});

// --- File -------------------------------------------------------------------------

it('files a complaint about the user\'s trip and notifies the complaint handlers', function () {
    $manager = apiComplaintUser('manager1', 'transport-manager');
    $employee = apiComplaintUser('emp1', 'employee');
    $trip = apiComplaintTrip($employee);
    Sanctum::actingAs($employee);

    $this->postJson('/api/v1/complaints', apiComplaintInput($trip, ['priority' => 'critical']))
        ->assertCreated()
        ->assertJsonPath('data.status', 'open')
        ->assertJsonPath('data.priority', 'low')
        ->assertJsonPath('data.category_label', 'Vehicle Condition')
        ->assertJsonPath('data.vehicle_rating', 2)
        ->assertJsonPath('data.trip.id', $trip->id)
        ->assertJsonPath('data.submitter.id', $employee->id)
        ->assertJsonPath('data.is_mine', true);

    expect(TripFeedback::first()->submitted_by)->toBe($employee->id)
        ->and($manager->fresh()->notifications->pluck('data.message')->join(' '))->toContain("New complaint on trip {$trip->trip_number}");
});

it('refuses a complaint about a trip the user has nothing to do with', function () {
    $employee = apiComplaintUser('emp1', 'employee');
    $trip = apiComplaintTrip(apiComplaintUser('emp2', 'employee'));
    Sanctum::actingAs($employee);

    $this->postJson('/api/v1/complaints', apiComplaintInput($trip))
        ->assertStatus(422)
        ->assertJsonPath('errors.trip_id.0', 'You can only submit feedback for a trip you requested, rode on, or drove.');

    expect(TripFeedback::count())->toBe(0);
});

it('returns the form errors for an incomplete complaint', function () {
    Sanctum::actingAs(apiComplaintUser('emp1', 'employee'));

    $this->postJson('/api/v1/complaints', ['type' => 'shout', 'driver_rating' => 9])
        ->assertStatus(422)
        ->assertJsonValidationErrors(['trip_id', 'type', 'category', 'subject', 'description', 'driver_rating']);
});

// --- List and detail --------------------------------------------------------------

it('lists only the employee\'s own complaints, newest first', function () {
    $employee = apiComplaintUser('emp1', 'employee');
    $other = apiComplaintUser('emp2', 'employee');
    $trip = apiComplaintTrip($employee);
    $older = apiComplaint($trip, $employee);
    $older->forceFill(['created_at' => now()->subDay()])->save();
    $newer = apiComplaint($trip, $employee, ['status' => 'resolved', 'resolution_notes' => 'Driver warned.']);
    apiComplaint($trip, $other);
    Sanctum::actingAs($employee);

    $this->getJson('/api/v1/complaints')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.id', $newer->id)
        ->assertJsonPath('data.0.resolution_notes', 'Driver warned.')
        ->assertJsonPath('data.1.id', $older->id)
        ->assertJsonStructure(['data', 'links', 'meta']);

    $this->getJson('/api/v1/complaints?status[]=open')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $older->id);
});

it('shows a manager every complaint, or only their own with mine=1', function () {
    $manager = apiComplaintUser('manager1', 'transport-manager');
    $employee = apiComplaintUser('emp1', 'employee');
    $trip = apiComplaintTrip($employee);
    apiComplaint($trip, $employee);
    $own = apiComplaint($trip, $manager);
    Sanctum::actingAs($manager);

    $this->getJson('/api/v1/complaints')->assertOk()->assertJsonCount(2, 'data');
    $this->getJson('/api/v1/complaints?mine=1')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.id', $own->id);
});

it('shows one complaint to its submitter but not to another employee', function () {
    $employee = apiComplaintUser('emp1', 'employee');
    $complaint = apiComplaint(apiComplaintTrip($employee), $employee);

    Sanctum::actingAs($employee);
    $this->getJson("/api/v1/complaints/{$complaint->id}")
        ->assertOk()
        ->assertJsonPath('data.id', $complaint->id)
        ->assertJsonPath('data.status', 'open');

    Sanctum::actingAs(apiComplaintUser('emp2', 'employee'));
    $this->getJson("/api/v1/complaints/{$complaint->id}")->assertForbidden();
});

it('hides the submitter of an anonymous complaint from everyone but the submitter', function () {
    $manager = apiComplaintUser('manager1', 'transport-manager');
    $employee = apiComplaintUser('emp1', 'employee');
    $complaint = apiComplaint(apiComplaintTrip($employee), $employee, ['is_anonymous' => true]);

    Sanctum::actingAs($manager);
    $response = $this->getJson("/api/v1/complaints/{$complaint->id}")
        ->assertOk()
        ->assertJsonPath('data.is_anonymous', true)
        ->assertJsonPath('data.submitter', null)
        ->assertJsonPath('data.is_mine', false);
    expect($response->getContent())->not->toContain('Emp1');

    $this->getJson('/api/v1/complaints')->assertOk()->assertJsonPath('data.0.submitter', null);

    Sanctum::actingAs($employee);
    $this->getJson("/api/v1/complaints/{$complaint->id}")
        ->assertOk()
        ->assertJsonPath('data.submitter.id', $employee->id);
});

// --- Access -----------------------------------------------------------------------

it('needs a token and the complaint permissions', function () {
    $this->getJson('/api/v1/complaints')->assertUnauthorized();

    $nobody = User::factory()->create(['user_type' => 'employee']);
    Sanctum::actingAs($nobody);

    $this->getJson('/api/v1/complaints')->assertForbidden();
    $this->getJson('/api/v1/complaints/options')->assertForbidden();
    $this->postJson('/api/v1/complaints', [])->assertForbidden();
});

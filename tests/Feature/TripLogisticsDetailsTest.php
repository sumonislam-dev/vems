<?php

use App\Models\Department;
use App\Models\Logistics;
use App\Models\Trip;
use App\Models\TripAuditLog;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Free-text logistics details beside the logistics picked from the list:
 * anything not on the list, and details copied from the paper requisition.
 */
function makeLogisticsDetailsUser(): User
{
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['view-trips', 'create-trips', 'edit-trips'] as $permission) {
        Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
    }
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $username = 'logistics-details-'.uniqid();
    $user = User::create([
        'email_verified_at' => now(),
        'name' => 'Logistics Details User',
        'username' => $username,
        'email' => $username.'@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);
    $user->givePermissionTo(['view-trips', 'create-trips', 'edit-trips']);

    return $user;
}

function logisticsDetailsPayload(array $overrides = []): array
{
    return array_merge([
        'priority' => 'medium',
        'trip_type' => 'inspection',
        'scheduled_date' => '2027-02-01',
        'scheduled_start_time' => '08:00',
        'scheduled_end_time' => '09:00',
    ], $overrides);
}

it('saves logistics details typed beside the logistics picked from the list', function () {
    $user = makeLogisticsDetailsUser();
    $hub = Logistics::create(['name' => 'Gazipur Hub', 'status' => true, 'department_id' => Department::create(['name' => 'Ops', 'code' => 'OPS'])->id]);

    $this->actingAs($user)->post('/trips', logisticsDetailsPayload([
        'logistics_ids' => [$hub->id],
        'logistics_details' => "Generator from Mirpur store\nRequisition no. 4521 (hard copy)",
    ]))->assertSessionHasNoErrors();

    $trip = Trip::where('requested_by', $user->id)->latest('id')->firstOrFail();
    expect($trip->logistics_details)->toBe("Generator from Mirpur store\nRequisition no. 4521 (hard copy)")
        ->and($trip->logistics->pluck('id')->all())->toBe([$hub->id]);

    $this->actingAs($user)->get("/trips/{$trip->id}")
        ->assertInertia(fn ($page) => $page->where('trip.logistics_details', $trip->logistics_details));
});

it('changes and clears logistics details on edit, recorded in the trip history', function () {
    $user = makeLogisticsDetailsUser();

    $this->actingAs($user)->post('/trips', logisticsDetailsPayload(['logistics_details' => 'Two ladders']))->assertSessionHasNoErrors();
    $trip = Trip::where('requested_by', $user->id)->latest('id')->firstOrFail();

    $this->actingAs($user)->put("/trips/{$trip->id}", logisticsDetailsPayload(['logistics_details' => 'Three ladders']))->assertSessionHasNoErrors();
    expect($trip->fresh()->logistics_details)->toBe('Three ladders');

    $log = TripAuditLog::where('trip_id', $trip->id)->where('action', 'updated')->latest('id')->firstOrFail();
    expect($log->old_values['logistics_details'])->toBe('Two ladders')
        ->and($log->new_values['logistics_details'])->toBe('Three ladders');

    $this->actingAs($user)->put("/trips/{$trip->id}", logisticsDetailsPayload(['logistics_details' => '']))->assertSessionHasNoErrors();
    expect($trip->fresh()->logistics_details)->toBeNull();
});

it('copies logistics details onto every trip of a recurring batch', function () {
    $user = makeLogisticsDetailsUser();

    $this->actingAs($user)->post('/trips/recurring', logisticsDetailsPayload([
        'recurring_start_date' => '2027-02-01',
        'recurring_end_date' => '2027-02-03',
        'logistics_details' => 'Water for 20 people',
    ]))->assertSessionHasNoErrors();

    expect(Trip::where('requested_by', $user->id)->pluck('logistics_details')->unique()->all())->toBe(['Water for 20 people'])
        ->and(Trip::where('requested_by', $user->id)->count())->toBe(3);
});

it('rejects logistics details longer than 5000 characters', function () {
    $user = makeLogisticsDetailsUser();

    $this->actingAs($user)->post('/trips', logisticsDetailsPayload(['logistics_details' => str_repeat('a', 5001)]))
        ->assertSessionHasErrors('logistics_details');
});

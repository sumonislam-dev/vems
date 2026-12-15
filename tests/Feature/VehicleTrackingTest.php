<?php

use App\Models\User;
use App\Models\Vehicle;
use App\Models\Zone;
use App\Services\VehicleTracking\NitsClient;
use App\Services\VehicleTracking\NitsPointMapper;
use App\Services\VehicleTracking\TrackerUnavailableException;
use App\Services\VehicleTracking\VehicleLocationRecorder;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Field names are fake here on purpose: the real NITS names are not confirmed
 * yet (docs/MOBILE_APP_PLAN.md §4A.13), so each test sets its own mapping.
 */
function useNitsFields(array $overrides = []): void
{
    config()->set('services.nits.user_name', 'test-account');
    config()->set('services.nits.records_key', null);
    config()->set('services.nits.timezone', 'Asia/Dhaka');
    config()->set('services.nits.fields', array_merge([
        'latitude' => 'lat',
        'longitude' => 'lng',
        'time' => 'dt',
        'speed' => 'spd',
        'heading' => 'hdg',
        'speed_unit' => 'kmh',
    ], $overrides));
}

function trackedVehicle(array $attributes = []): Vehicle
{
    return Vehicle::create(array_merge([
        'brand' => 'Toyota',
        'model' => 'Hiace',
        'registration_number' => 'TRK-'.uniqid(),
        'is_active' => true,
        'status' => 'available',
        'tracker_device_number' => '33803090'.uniqid(),
    ], $attributes));
}

it('parses a JSON object inside the HTML pre block the vendor returns', function () {
    $body = '<html><body><pre>{"success":true,"message":"Record Found.","records":[{"lat":23.8,"lng":90.4,"dt":"2026-11-04 10:00:00"}]}</pre></body></html>';

    config()->set('services.nits.records_key', 'records');

    expect((new NitsClient)->parse($body))->toHaveCount(1);
});

it('returns no records when the response has no record list', function () {
    config()->set('services.nits.records_key', 'records');

    expect((new NitsClient)->parse('<pre>{"success":true,"device_details":"No Record Found."}</pre>'))->toBe([]);
});

it('rejects a response that is not JSON', function () {
    expect(fn () => (new NitsClient)->parse('<html>Service down</html>'))
        ->toThrow(TrackerUnavailableException::class);
});

it('sends the window in the vendor timezone with the account and device', function () {
    useNitsFields();
    config()->set('services.nits.base_url', 'https://vendor.test/api.php');
    Http::fake(['vendor.test/*' => Http::response('<pre>[]</pre>', 200)]);

    $to = Carbon::parse('2026-11-04 10:05:00', 'UTC');
    $from = $to->copy()->subMinutes(5);

    (new NitsClient)->fetchWindow('33803090', $from, $to);

    Http::assertSent(fn ($request) => $request['user_name'] === 'test-account'
        && $request['device_number'] === '33803090'
        && $request['date'] === '2026-11-04'
        && $request['s_time'] === '16:00:00'
        && $request['e_time'] === '16:05:00');
});

it('maps a raw record using the configured field names', function () {
    useNitsFields();

    $point = (new NitsPointMapper)->map(['lat' => 23.81, 'lng' => 90.41, 'dt' => '2026-11-04 10:00:00', 'spd' => 40, 'hdg' => 370]);

    expect($point['latitude'])->toBe(23.81)
        ->and($point['speed_kmh'])->toBe(40.0)
        ->and($point['heading_degrees'])->toBe(10)
        ->and($point['recorded_at']->timezone(config('app.timezone'))->format('H:i'))->toBe('10:00');
});

it('converts knots to km/h when the vendor reports knots', function () {
    useNitsFields(['speed_unit' => 'knots']);

    $point = (new NitsPointMapper)->map(['lat' => 23.8, 'lng' => 90.4, 'dt' => '2026-11-04 10:00:00', 'spd' => 10]);

    expect($point['speed_kmh'])->toBe(18.52);
});

it('skips a record when a required field is missing or out of range', function () {
    useNitsFields();

    expect((new NitsPointMapper)->map(['lng' => 90.4, 'dt' => '2026-11-04 10:00:00']))->toBeNull()
        ->and((new NitsPointMapper)->map(['lat' => 200, 'lng' => 90.4, 'dt' => '2026-11-04 10:00:00']))->toBeNull();
});

it('reports the mapping as unconfigured until the required fields are set', function () {
    useNitsFields(['latitude' => null]);

    expect((new NitsPointMapper)->isConfigured())->toBeFalse();
});

it('stores a point and updates the vehicle snapshot', function () {
    $vehicle = trackedVehicle();
    $at = now()->subMinutes(2)->setTimezone(config('app.timezone'))->startOfSecond();

    $result = app(VehicleLocationRecorder::class)->record($vehicle, [[
        'recorded_at' => $at,
        'latitude' => 23.81,
        'longitude' => 90.41,
        'speed_kmh' => 35.0,
        'heading_degrees' => 90,
    ]], 'vendor_api', '33803090');

    expect($result)->toBe(['accepted' => 1, 'duplicate' => 0, 'rejected' => 0]);

    $vehicle->refresh();
    expect((float) $vehicle->last_latitude)->toBe(23.81)
        ->and($vehicle->last_location_at->equalTo($at))->toBeTrue();
});

it('ignores a point it has already stored', function () {
    $vehicle = trackedVehicle();
    $point = [
        'recorded_at' => now()->subMinutes(3)->startOfSecond(),
        'latitude' => 23.81,
        'longitude' => 90.41,
        'speed_kmh' => null,
        'heading_degrees' => null,
    ];

    $recorder = app(VehicleLocationRecorder::class);
    $recorder->record($vehicle, [$point], 'vendor_api', '33803090');
    $second = $recorder->record($vehicle, [$point], 'vendor_api', '33803090');

    expect($second)->toBe(['accepted' => 0, 'duplicate' => 1, 'rejected' => 0])
        ->and(DB::table('vehicle_locations')->where('vehicle_id', $vehicle->id)->count())->toBe(1);
});

it('rejects a point timestamped in the future', function () {
    $vehicle = trackedVehicle();

    $result = app(VehicleLocationRecorder::class)->record($vehicle, [[
        'recorded_at' => now()->addHour(),
        'latitude' => 23.81,
        'longitude' => 90.41,
        'speed_kmh' => null,
        'heading_degrees' => null,
    ]]);

    expect($result['rejected'])->toBe(1)
        ->and(DB::table('vehicle_locations')->count())->toBe(0);
});

it('rejects a point that implies an impossible speed from the previous point', function () {
    $vehicle = trackedVehicle();
    $recorder = app(VehicleLocationRecorder::class);
    $start = now()->subMinutes(10)->startOfSecond();

    $recorder->record($vehicle, [[
        'recorded_at' => $start,
        'latitude' => 23.80,
        'longitude' => 90.40,
        'speed_kmh' => null,
        'heading_degrees' => null,
    ]]);

    // About 100 km away one minute later
    $result = $recorder->record($vehicle, [[
        'recorded_at' => $start->copy()->addMinute(),
        'latitude' => 24.70,
        'longitude' => 90.40,
        'speed_kmh' => null,
        'heading_degrees' => null,
    ]]);

    expect($result['rejected'])->toBe(1);
});

it('does not move the current position backwards for an older point', function () {
    $vehicle = trackedVehicle();
    $recorder = app(VehicleLocationRecorder::class);
    $newer = now()->subMinutes(1)->startOfSecond();

    $recorder->record($vehicle, [[
        'recorded_at' => $newer, 'latitude' => 23.82, 'longitude' => 90.42, 'speed_kmh' => null, 'heading_degrees' => null,
    ]]);
    $recorder->record($vehicle, [[
        'recorded_at' => $newer->copy()->subMinutes(2), 'latitude' => 23.70, 'longitude' => 90.30, 'speed_kmh' => null, 'heading_degrees' => null,
    ]]);

    $vehicle->refresh();
    expect((float) $vehicle->last_latitude)->toBe(23.82)
        ->and(DB::table('vehicle_locations')->where('vehicle_id', $vehicle->id)->count())->toBe(2);
});

it('polls the vendor for each vehicle with a tracker and stores the mapped points', function () {
    useNitsFields();
    config()->set('services.nits.base_url', 'https://vendor.test/api.php');

    $vehicle = trackedVehicle(['tracker_device_number' => '33803090']);
    trackedVehicle(['tracker_device_number' => null]);

    Http::fake(['vendor.test/*' => Http::response(
        '<pre>'.json_encode([
            ['lat' => 23.81, 'lng' => 90.41, 'dt' => now()->subMinutes(2)->format('Y-m-d H:i:s'), 'spd' => 20],
            ['lat' => 23.81, 'lng' => 90.41],
        ]).'</pre>',
        200
    )]);

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    Http::assertSentCount(1);
    expect(DB::table('vehicle_locations')->where('vehicle_id', $vehicle->id)->count())->toBe(1);
});

it('keeps polling other vehicles when one vendor call fails', function () {
    useNitsFields();
    config()->set('services.nits.base_url', 'https://vendor.test/api.php');

    $failing = trackedVehicle(['tracker_device_number' => '11111111']);
    $working = trackedVehicle(['tracker_device_number' => '22222222']);

    Http::fake(function ($request) {
        if (str_contains($request->url(), 'device_number=11111111')) {
            return Http::response('boom', 500);
        }

        return Http::response('<pre>['.json_encode([
            'lat' => 23.81, 'lng' => 90.41, 'dt' => now()->subMinutes(2)->format('Y-m-d H:i:s'),
        ]).']</pre>', 200);
    });

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    expect(DB::table('vehicle_locations')->where('vehicle_id', $failing->id)->count())->toBe(0)
        ->and(DB::table('vehicle_locations')->where('vehicle_id', $working->id)->count())->toBe(1);
});

it('does nothing when the vendor account is not configured', function () {
    useNitsFields();
    config()->set('services.nits.user_name', null);
    Http::fake();

    trackedVehicle();

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    Http::assertNothingSent();
});

it('does nothing when the field mapping is not configured', function () {
    useNitsFields(['latitude' => null]);
    Http::fake();

    trackedVehicle();

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    Http::assertNothingSent();
});

it('lists the latest vehicle positions to users with view-vehicle-tracking', function () {
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'view-vehicle-tracking', 'guard_name' => 'web']);

    Permission::firstOrCreate(['name' => 'view-all-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $user->givePermissionTo(['view-vehicle-tracking', 'view-all-zones']);

    // Snapshot columns are not mass-assignable, so set them directly
    $tracked = trackedVehicle();
    DB::table('vehicles')->where('id', $tracked->id)->update([
        'last_latitude' => 23.81, 'last_longitude' => 90.41, 'last_location_at' => now()->subMinutes(2),
    ]);
    trackedVehicle(['tracker_device_number' => null]);

    $this->actingAs($user)
        ->getJson(route('vehicles.locations'))
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.is_stale', false);
});

it('forbids the latest vehicle positions without view-vehicle-tracking', function () {
    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);

    $this->actingAs($user)
        ->getJson(route('vehicles.locations'))
        ->assertForbidden();
});

it('maps the live vendor response with the confirmed default field names', function () {
    config()->set('services.nits.user_name', 'test-account');

    $body = '<pre>{"success":1,"message":"Record Found.","device_details":[{"date":"2026-11-04","time":"10:14:29","lat":"23.937240","lng":"90.474560"}]}</pre>';
    $client = new NitsClient;
    $mapper = new NitsPointMapper;

    $records = $client->parse($body);
    $point = $mapper->map($records[0]);

    expect($records)->toHaveCount(1)
        ->and($mapper->isConfigured())->toBeTrue()
        ->and($point['latitude'])->toBe(23.93724)
        ->and($point['longitude'])->toBe(90.47456)
        ->and($point['speed_kmh'])->toBeNull()
        ->and($point['recorded_at']->timezone(config('services.nits.timezone'))->format('Y-m-d H:i:s'))->toBe('2026-11-04 10:14:29');
});

it('returns a vehicle trail of the last hour, oldest first', function () {
    Permission::firstOrCreate(['name' => 'view-vehicle-tracking', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'view-all-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $user->givePermissionTo(['view-vehicle-tracking', 'view-all-zones']);

    $vehicle = trackedVehicle();
    $recorder = app(VehicleLocationRecorder::class);
    $recorder->record($vehicle, [
        ['recorded_at' => now()->subMinutes(30)->startOfSecond(), 'latitude' => 23.80, 'longitude' => 90.40, 'speed_kmh' => null, 'heading_degrees' => null],
        ['recorded_at' => now()->subMinutes(10)->startOfSecond(), 'latitude' => 23.81, 'longitude' => 90.41, 'speed_kmh' => null, 'heading_degrees' => null],
        ['recorded_at' => now()->subHours(3)->startOfSecond(), 'latitude' => 23.70, 'longitude' => 90.30, 'speed_kmh' => null, 'heading_degrees' => null],
    ]);

    $this->actingAs($user)
        ->getJson(route('vehicles.trail', $vehicle))
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->assertJsonPath('data.0.latitude', 23.8)
        ->assertJsonPath('data.1.latitude', 23.81);
});

it('serves the live tracking page only to users with view-vehicle-tracking', function () {
    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);

    $this->actingAs($user)->get(route('vehicles.tracking'))->assertForbidden();
});

it('includes the zone of each vehicle position for the zone filter', function () {
    Permission::firstOrCreate(['name' => 'view-vehicle-tracking', 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'view-all-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $user->givePermissionTo(['view-vehicle-tracking', 'view-all-zones']);

    $zoneId = testZoneId();
    $vehicle = trackedVehicle(['zone_id' => $zoneId]);
    DB::table('vehicles')->where('id', $vehicle->id)->update(['last_latitude' => 23.8, 'last_longitude' => 90.4, 'last_location_at' => now()]);

    $this->actingAs($user)
        ->getJson(route('vehicles.locations'))
        ->assertOk()
        ->assertJsonPath('data.0.zone_id', $zoneId)
        ->assertJsonPath('data.0.zone', 'Test Zone');
});

function zoneWithNits(string $code, ?string $account, ?string $url): Zone
{
    return Zone::create([
        'name' => 'Zone '.$code,
        'code' => $code,
        'is_active' => true,
        'nits_user_name' => $account,
        'nits_api_url' => $url,
    ]);
}

it('polls each vehicle with its own zone account and URL', function () {
    useNitsFields();
    config()->set('services.nits.user_name', null);

    $dhaka = zoneWithNits('DHK-T', 'rscbd', 'https://vendor.test/rscbd.php');
    $ctg = zoneWithNits('CTG-T', 'rscbdctg', 'https://vendor.test/rscbdctg.php');

    $dhakaVehicle = trackedVehicle(['zone_id' => $dhaka->id, 'tracker_device_number' => '25847882']);
    $ctgVehicle = trackedVehicle(['zone_id' => $ctg->id, 'tracker_device_number' => '87880514']);

    Http::fake(['vendor.test/*' => Http::response('<pre>[]</pre>', 200)]);

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://vendor.test/rscbd.php')
        && $r['user_name'] === 'rscbd' && $r['device_number'] === '25847882');
    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://vendor.test/rscbdctg.php')
        && $r['user_name'] === 'rscbdctg' && $r['device_number'] === '87880514');
    expect($dhakaVehicle->id)->not->toBe($ctgVehicle->id);
});

it('falls back to the default account for a zone without one', function () {
    useNitsFields();
    config()->set('services.nits.base_url', 'https://vendor.test/default.php');

    $zone = zoneWithNits('NOA-T', null, null);
    trackedVehicle(['zone_id' => $zone->id, 'tracker_device_number' => '33803090']);

    Http::fake(['vendor.test/*' => Http::response('<pre>[]</pre>', 200)]);

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    Http::assertSent(fn ($r) => str_starts_with($r->url(), 'https://vendor.test/default.php')
        && $r['user_name'] === 'test-account');
});

it('skips a vehicle whose zone has no account and no default', function () {
    useNitsFields();
    config()->set('services.nits.user_name', null);

    $zone = zoneWithNits('NON-T', null, null);
    trackedVehicle(['zone_id' => $zone->id]);

    Http::fake();

    $this->artisan('vems:poll-vehicle-locations')->assertSuccessful();

    Http::assertNothingSent();
});

it('counts a rejected account as a failure instead of no data', function () {
    useNitsFields();
    config()->set('services.nits.base_url', 'https://vendor.test/api.php');

    $zone = zoneWithNits('WRG-T', 'rscbd', 'https://vendor.test/api.php');
    $vehicle = trackedVehicle(['zone_id' => $zone->id, 'tracker_device_number' => '87880514']);

    Http::fake(['vendor.test/*' => Http::response('<pre>{"success": 0, "message": "Wrong Information"}</pre>', 200)]);

    $this->artisan('vems:poll-vehicle-locations')
        ->expectsOutputToContain('failed: 1')
        ->assertSuccessful();

    expect(DB::table('vehicle_locations')->where('vehicle_id', $vehicle->id)->count())->toBe(0);
});

it('saves the vendor account and URL on a zone through the zone form route', function () {
    Permission::firstOrCreate(['name' => 'edit-zones', 'guard_name' => 'web']);
    app()[PermissionRegistrar::class]->forgetCachedPermissions();

    $user = User::factory()->create(['user_type' => 'employee', 'status' => 'active']);
    $user->givePermissionTo('edit-zones');
    $zone = Zone::create(['name' => 'Form Zone', 'code' => 'FRM', 'is_active' => true]);

    $this->actingAs($user)->patch(route('zones.update', $zone), [
        'name' => 'Form Zone',
        'code' => 'FRM',
        'is_active' => '1',
        'nits_user_name' => 'rscbdctg',
        'nits_api_url' => 'https://atom.nits.com.bd:8080/ntrack/nits_api/rscbdctg.php',
    ])->assertRedirect();

    $zone->refresh();
    expect($zone->nits_user_name)->toBe('rscbdctg')
        ->and($zone->nits_api_url)->toBe('https://atom.nits.com.bd:8080/ntrack/nits_api/rscbdctg.php');
});

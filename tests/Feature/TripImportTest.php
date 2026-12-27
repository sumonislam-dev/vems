<?php

use App\Imports\TripsImport;
use App\Models\Department;
use App\Models\Factory;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRoute;
use App\Models\Zone;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

/**
 * Trips > Import Trips: one pending trip request per row, saved like the
 * trip form; bad rows are skipped and reported, the rest still import.
 */
function seedTripImportPermissions(): void
{
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
    foreach (['view-trips', 'create-trips', 'import-trips', 'approve-trips', 'assign-vehicles'] as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    app()[PermissionRegistrar::class]->forgetCachedPermissions();
}

function tripImporter(array $permissions = ['view-trips', 'import-trips']): User
{
    $user = User::create([
        'email_verified_at' => now(),
        'name' => 'Trip Importer',
        'username' => 'trip_importer_'.uniqid(),
        'email' => 'trip_importer_'.uniqid().'@example.com',
        'user_type' => 'employee',
        'status' => 'active',
        'password' => Hash::make('password'),
    ]);
    $user->givePermissionTo($permissions);

    return $user;
}

/**
 * A CSV upload: the header row plus the given rows (keyed by column, any
 * column left out is blank).
 *
 * @param  array<int, array<string, mixed>>  $rows
 */
function tripImportFile(array $rows): UploadedFile
{
    $lines = [implode(',', TripsImport::COLUMNS)];
    foreach ($rows as $row) {
        $lines[] = implode(',', array_map(
            fn ($column) => '"'.str_replace('"', '""', (string) ($row[$column] ?? '')).'"',
            TripsImport::COLUMNS
        ));
    }

    return UploadedFile::fake()->createWithContent('trips.csv', implode("\n", $lines)."\n");
}

function tripImportRow(array $overrides = []): array
{
    return array_merge([
        'scheduled_date' => '2026-12-28',
        'start_time' => '08:00',
        'end_time' => '17:00',
        'trip_type' => 'inspection',
        'priority' => 'high',
    ], $overrides);
}

/**
 * The skipped rows of the last import's report: row number => its
 * problems as "column: message".
 *
 * @return array<int, array<int, string>>
 */
function tripImportProblems(): array
{
    return collect(session('import_report')['rows'])
        ->where('status', 'skipped')
        ->mapWithKeys(fn ($row) => [$row['row'] => array_map(fn ($error) => "{$error['column']}: {$error['message']}", $row['errors'])])
        ->all();
}

function tripImportVehicle(string $registration, ?int $capacity = null): Vehicle
{
    return Vehicle::create(['brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => $registration, 'capacity' => $capacity, 'is_active' => true]);
}

// --- importing --------------------------------------------------------------

it('creates one pending trip per row, requested by the importer, with its department headcount, route and factories', function () {
    seedTripImportPermissions();
    $importer = tripImporter();
    $accounts = Department::create(['name' => 'Accounts', 'code' => 'ACC']);
    $route = VehicleRoute::create(['name' => 'Gazipur Loop']);
    $factoryA = Factory::create(['account_id' => '9245', 'name' => 'Factory A', 'status' => 'active']);
    $factoryB = Factory::create(['account_id' => '9312', 'name' => 'Factory B', 'status' => 'active']);

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow([
            'trip_type' => 'Training', 'priority' => 'LOW', 'department_code' => 'acc', 'passenger_count' => 6,
            'route_id' => $route->id, 'factory_ids' => '9245, 9312',
            'start_location' => 'Head Office', 'end_location' => 'Training Centre', 'description' => 'Fire safety training',
        ]),
        tripImportRow(['scheduled_date' => '29/12/2026', 'start_time' => '7:00', 'end_time' => '08:30:00', 'trip_type' => 'officials']),
    ])])->assertSessionHas('success', 'Imported all 2 row(s). The trips are pending approval.');

    $training = Trip::where('trip_type', 'training')->sole();
    expect($training->status)->toBe('pending')
        ->and($training->requested_by)->toBe($importer->id)
        ->and($training->schedule_type)->toBe('training')
        ->and($training->priority)->toBe('low')
        ->and($training->department_id)->toBe($accounts->id)
        ->and($training->vehicle_route_id)->toBe($route->id)
        ->and($training->vehicle_id)->toBeNull()
        ->and($training->end_location)->toBe('Training Centre')
        ->and($training->trip_number)->not->toBeEmpty()
        ->and($training->departments->pluck('pivot.count', 'id')->all())->toBe([$accounts->id => 6])
        ->and($training->factories->pluck('id')->sort()->values()->all())->toBe([$factoryA->id, $factoryB->id]);

    $officials = Trip::where('trip_type', 'officials')->sole();
    expect($officials->scheduled_date->toDateString())->toBe('2026-12-29')
        ->and(substr($officials->scheduled_start_time, 0, 5))->toBe('07:00')
        ->and(substr($officials->scheduled_end_time, 0, 5))->toBe('08:30');
});

it('reads Excel date and time cells, which arrive as numbers', function () {
    seedTripImportPermissions();
    $importer = tripImporter();

    // 46019 = 2025-12-28; 0.375 = 09:00; 0.5 = 12:00
    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['scheduled_date' => '46019', 'start_time' => '0.375', 'end_time' => '0.5']),
    ])])->assertSessionHas('success');

    $trip = Trip::sole();
    expect($trip->scheduled_date->toDateString())->toBe('2025-12-28')
        ->and(substr($trip->scheduled_start_time, 0, 5))->toBe('09:00')
        ->and(substr($trip->scheduled_end_time, 0, 5))->toBe('12:00');
});

it('skips rows with mistakes, imports the rest and lists the skipped rows', function () {
    seedTripImportPermissions();
    $importer = tripImporter();
    Department::create(['name' => 'Accounts', 'code' => 'ACC']);

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(),                                                     // row 2: fine
        tripImportRow(['start_time' => '17:00', 'end_time' => '08:00']),    // row 3: ends before it starts
        tripImportRow(['trip_type' => 'visit']),                             // row 4: unknown type
        tripImportRow(['department_code' => 'XYZ']),                         // row 5: unknown department
        tripImportRow(['passenger_count' => 5]),                             // row 6: count without department
        tripImportRow(['scheduled_date' => 'next monday']),                  // row 7: not a date
        tripImportRow(['department_code' => 'ACC', 'passenger_count' => 3]), // row 8: fine
    ])]);

    expect(Trip::count())->toBe(2)
        ->and(session('warning'))->toBe('Imported 2 of 7 row(s); 5 row(s) skipped. See the import report for the reasons.')
        ->and(tripImportProblems())->toBe([
            3 => ['end_time: end_time must be later than start_time.'],
            4 => ['trip_type: Trip type "visit" is not valid. Allowed: inspection, pick-up, drop-off, training, complaints, CVV, Incident Inspection, officials, Assigned.'],
            5 => ['department_code: Unknown department code "XYZ".'],
            6 => ['department_code: department_code is required when passenger_count is set.'],
            7 => ['scheduled_date: scheduled_date must be a date like 2026-12-31.'],
        ]);
});

it('reports every row of the file: which became which trip, and which were skipped with the values read', function () {
    seedTripImportPermissions();
    $importer = tripImporter();

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['end_location' => 'Gazipur']),
        tripImportRow(['priority' => 'asap', 'trip_type' => 'visit', 'vehicle_registration' => 'DHK-1']),
        tripImportRow(['vehicle_registration' => 'DHK-1']),
    ])]);

    $report = session('import_report');
    $trips = Trip::orderBy('id')->get();

    expect($report)->toMatchArray([
        'title' => 'Trip import report',
        'file_name' => 'trips.csv',
        'stopped' => null,
        'columns' => TripsImport::COLUMNS,
        'total_rows' => 3,
        'imported_count' => 2,
        'skipped_count' => 1,
    ])
        ->and(array_column($report['rows'], 'row'))->toBe([2, 3, 4])
        ->and(array_column($report['rows'], 'status'))->toBe(['imported', 'skipped', 'imported'])
        ->and(array_column($report['rows'], 'trip_number'))->toBe([$trips[0]->trip_number, null, $trips[1]->trip_number])
        ->and($report['rows'][0]['values']['end_location'])->toBe('Gazipur')
        // Both problems of the skipped row, and what was read from it
        ->and(array_column($report['rows'][1]['errors'], 'column'))->toBe(['trip_type', 'priority'])
        ->and($report['rows'][1]['values'])->toMatchArray(['trip_type' => 'visit', 'priority' => 'asap', 'scheduled_date' => '2026-12-28'])
        // Someone who can't assign vehicles is told the vehicle was not set
        ->and($report['rows'][2]['notes'])->toBe(["Vehicle DHK-1 not set: you can't assign vehicles, so Logistics assigns one after approval."]);
});

it('accepts the downloaded skipped-rows file again once fixed, ignoring its errors column', function () {
    seedTripImportPermissions();
    $importer = tripImporter();

    // The report's "skipped rows to fix" CSV: the import columns plus "errors"
    $values = array_map(fn ($column) => tripImportRow()[$column] ?? '', TripsImport::COLUMNS);
    $csv = implode(',', [...TripsImport::COLUMNS, 'errors'])."\n"
        .implode(',', [...$values, '"row 3: trip_type: Trip type ""visit"" is not valid."'])."\n";

    $this->actingAs($importer)->post(route('trips.import'), ['file' => UploadedFile::fake()->createWithContent('trips_skipped_rows.csv', $csv)])
        ->assertSessionHas('success', 'Imported all 1 row(s). The trips are pending approval.');

    expect(Trip::count())->toBe(1);
});

it('ignores blank rows and says so when a file has no trips', function () {
    seedTripImportPermissions();
    $importer = tripImporter();

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([[]])])
        ->assertSessionHas('warning', 'No trips found in the file. Fill in the "Trips" sheet of the template, one row per trip.');

    expect(Trip::count())->toBe(0);
});

// --- vehicles ---------------------------------------------------------------

it('books the vehicle in the file for an importer who assigns vehicles', function () {
    seedTripImportPermissions();
    $importer = tripImporter(['view-trips', 'import-trips', 'assign-vehicles']);
    $vehicle = tripImportVehicle('DHK-1');

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['vehicle_registration' => 'dhk-1']),
    ])])->assertSessionHas('success');

    $trip = Trip::sole();
    expect($trip->vehicle_id)->toBe($vehicle->id)
        ->and($trip->currentVehicleAssignment()->first()?->vehicle_id)->toBe($vehicle->id);
});

it('leaves the vehicle for Logistics when the importer cannot assign vehicles, as on the trip form', function () {
    seedTripImportPermissions();
    $importer = tripImporter();
    tripImportVehicle('DHK-1');

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['vehicle_registration' => 'DHK-1']),
        tripImportRow(['vehicle_registration' => 'NOT-A-VEHICLE']),
    ])])->assertSessionHas('success', 'Imported all 2 row(s). The trips are pending approval.');

    expect(Trip::whereNotNull('vehicle_id')->count())->toBe(0);
});

it('skips a row that books a vehicle an earlier row of the same file already took', function () {
    seedTripImportPermissions();
    $importer = tripImporter(['view-trips', 'import-trips', 'assign-vehicles']);
    tripImportVehicle('DHK-1');

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['vehicle_registration' => 'DHK-1', 'start_time' => '08:00', 'end_time' => '12:00']),
        tripImportRow(['vehicle_registration' => 'DHK-1', 'start_time' => '11:00', 'end_time' => '13:00']), // overlaps row 2
        tripImportRow(['vehicle_registration' => 'DHK-1', 'start_time' => '12:00', 'end_time' => '14:00']), // starts as row 2 ends
        tripImportRow(['vehicle_registration' => 'UNKNOWN-9']),
    ])])->assertSessionHas('warning', 'Imported 2 of 4 row(s); 2 row(s) skipped. See the import report for the reasons.');

    expect(Trip::count())->toBe(2)
        ->and(tripImportProblems())->toBe([
            3 => ['vehicle_registration: This vehicle is already booked on an overlapping trip on 2026-12-28.'],
            5 => ['vehicle_registration: Unknown vehicle "UNKNOWN-9".'],
        ]);
});

it('skips a row whose passengers do not fit the vehicle, except pick-up and drop-off runs', function () {
    seedTripImportPermissions();
    $importer = tripImporter(['view-trips', 'import-trips', 'assign-vehicles']);
    Department::create(['name' => 'Accounts', 'code' => 'ACC']);
    tripImportVehicle('SMALL-1', 4);
    tripImportVehicle('SMALL-2', 4);

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['vehicle_registration' => 'SMALL-1', 'department_code' => 'ACC', 'passenger_count' => 12]),
        tripImportRow(['vehicle_registration' => 'SMALL-2', 'department_code' => 'ACC', 'passenger_count' => 12, 'trip_type' => 'pick-up']),
    ])]);

    expect(Trip::sole()->trip_type)->toBe('pick-up')
        ->and(tripImportProblems())->toBe([
            2 => ['passenger_count: This vehicle seats 4, but 12 riders were selected (0 passengers, 12 department headcount).'],
        ]);
});

it('does not let a zoned importer use a vehicle from another zone', function () {
    seedTripImportPermissions();
    $mine = Zone::create(['code' => 'DHK', 'name' => 'Dhaka']);
    $other = Zone::create(['code' => 'CTG', 'name' => 'Chattogram']);
    $importer = tripImporter(['view-trips', 'import-trips', 'assign-vehicles']);
    $importer->update(['zone_id' => $mine->id]);
    Vehicle::create(['brand' => 'Toyota', 'model' => 'Hiace', 'registration_number' => 'CTG-1', 'zone_id' => $other->id, 'is_active' => true]);

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['vehicle_registration' => 'CTG-1']),
    ])]);

    expect(Trip::count())->toBe(0)
        ->and(tripImportProblems())->toBe([2 => ['vehicle_registration: Unknown vehicle "CTG-1".']]);
});

// --- notifications ----------------------------------------------------------

it('sends each approver one notification for the whole import, not one per trip', function () {
    seedTripImportPermissions();
    $importer = tripImporter();
    $approver = tripImporter(['view-trips', 'approve-trips']);

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(), tripImportRow(), tripImportRow(),
    ])])->assertSessionHas('success');

    expect($approver->notifications()->count())->toBe(1)
        ->and($approver->notifications()->first()->data['message'])->toBe('3 new trip requests imported by Trip Importer await approval.')
        ->and($importer->notifications()->count())->toBe(0);
});

it('gives a department head who gets one trip of the import that trip\'s id', function () {
    seedTripImportPermissions();
    Permission::firstOrCreate(['name' => 'approve-department-trips', 'guard_name' => 'web']);
    $importer = tripImporter();
    $head = tripImporter(['view-trips', 'approve-department-trips']);
    $accounts = Department::create(['name' => 'Accounts', 'code' => 'ACC', 'is_active' => true, 'head_id' => $head->id]);

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile([
        tripImportRow(['department_code' => 'ACC']), tripImportRow(),
    ])])->assertSessionHas('success');

    $trip = Trip::where('department_id', $accounts->id)->sole();

    expect($head->notifications()->sole()->data)
        ->toMatchArray(['type' => 'trip_requested', 'trip_id' => $trip->id]);
});

// --- template and permissions -----------------------------------------------

it('downloads a template whose first sheet has the import columns and no rows', function () {
    seedTripImportPermissions();
    Department::create(['name' => 'Accounts', 'code' => 'ACC', 'is_active' => true]);
    tripImportVehicle('DHK-1');
    $importer = tripImporter(['view-trips', 'import-trips', 'assign-vehicles']);

    $response = $this->actingAs($importer)->get(route('trips.import-template'));

    $response->assertOk();
    $response->assertDownload('trips_import_template.xlsx');

    $path = $response->baseResponse->getFile()->getPathname();
    $sheets = Excel::toArray(new class {}, $path, null, Maatwebsite\Excel\Excel::XLSX);
    // The Trips sheet's text-formatted cells read back as blank rows
    $filledRows = array_values(array_filter($sheets[0], fn ($row) => array_filter($row, fn ($cell) => $cell !== null) !== []));

    // Trips, Instructions, Examples, Trip Types, Departments, Vehicles, Routes, Factories
    expect($sheets)->toHaveCount(8)
        ->and($filledRows)->toBe([TripsImport::COLUMNS])
        ->and($sheets[2][0])->toBe(TripsImport::COLUMNS)
        ->and(collect($sheets[4])->pluck(0))->toContain('ACC')
        ->and(collect($sheets[5])->pluck(0))->toContain('DHK-1');
});

it('imports the example rows of the template once they are copied into the Trips sheet', function () {
    seedTripImportPermissions();
    Department::create(['name' => 'Accounts', 'code' => 'ACC', 'is_active' => true]);
    VehicleRoute::create(['name' => 'Gazipur Loop']);
    Factory::create(['account_id' => '9245', 'name' => 'Factory A', 'status' => 'active']);
    $importer = tripImporter();

    $template = $this->actingAs($importer)->get(route('trips.import-template'))->baseResponse->getFile()->getPathname();
    $examples = Excel::toArray(new class {}, $template, null, Maatwebsite\Excel\Excel::XLSX)[2];
    $rows = array_map(fn ($row) => array_combine(TripsImport::COLUMNS, $row), array_slice($examples, 1));

    $this->actingAs($importer)->post(route('trips.import'), ['file' => tripImportFile($rows)])
        ->assertSessionHas('success', 'Imported all 4 row(s). The trips are pending approval.');
});

it('leaves out the vehicles sheet for someone who cannot assign vehicles', function () {
    seedTripImportPermissions();
    $importer = tripImporter();

    $path = $this->actingAs($importer)->get(route('trips.import-template'))->baseResponse->getFile()->getPathname();

    expect(Excel::toArray(new class {}, $path, null, Maatwebsite\Excel\Excel::XLSX))->toHaveCount(7);
});

it('denies the trip import and its template to someone without import-trips', function () {
    seedTripImportPermissions();
    $user = tripImporter(['view-trips', 'create-trips']);

    $this->actingAs($user)->get(route('trips.import-template'))->assertForbidden();
    $this->actingAs($user)->post(route('trips.import'), ['file' => tripImportFile([tripImportRow()])])->assertForbidden();

    expect(Trip::count())->toBe(0);
});

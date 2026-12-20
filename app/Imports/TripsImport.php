<?php

namespace App\Imports;

use App\Http\Requests\TripFormRequest;
use App\Imports\Concerns\ReadsSpreadsheetCells;
use App\Models\Department;
use App\Models\Factory;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRoute;
use App\Services\TripCreator;
use Closure;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Concerns\RemembersRowNumber;
use Maatwebsite\Excel\Concerns\SkipsEmptyRows;
use Maatwebsite\Excel\Concerns\SkipsFailures;
use Maatwebsite\Excel\Concerns\SkipsOnFailure;
use Maatwebsite\Excel\Concerns\ToModel;
use Maatwebsite\Excel\Concerns\WithHeadingRow;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Concerns\WithValidation;
use Maatwebsite\Excel\Validators\Failure;

/**
 * Bulk-creates trip requests from an uploaded CSV/Excel file (the template
 * comes from TripsImportTemplate). Each row becomes one pending trip,
 * requested by the importer, saved through TripCreator exactly like the
 * trip form. Rows with errors are skipped and reported; the rest import.
 *
 * Columns (headers matched case-insensitively): see COLUMNS. Required:
 * scheduled_date, start_time, end_time, trip_type, priority. The passenger
 * count is saved as the department's headcount on the trip, so it needs a
 * department_code. vehicle_registration is used only when the importer may
 * assign vehicles (as on the form); the vehicle must be free at that time
 * and seat everyone. Rows are saved one by one, so a later row can't book a
 * vehicle an earlier row of the same file already took.
 */
class TripsImport implements SkipsEmptyRows, SkipsOnFailure, ToModel, WithHeadingRow, WithMultipleSheets, WithValidation
{
    use ReadsSpreadsheetCells, RemembersRowNumber, SkipsFailures;

    public const COLUMNS = [
        'scheduled_date', 'start_time', 'end_time', 'trip_type', 'priority',
        'department_code', 'passenger_count', 'vehicle_registration', 'route_id', 'factory_ids',
        'start_location', 'end_location', 'team_number', 'description', 'remarks', 'notes',
    ];

    public const PRIORITIES = ['low', 'medium', 'high', 'urgent'];

    /** @var Collection<int, Trip> trips created so far */
    public Collection $trips;

    /** @var array<int, array<string, mixed>> report rows of the trips created, see report() */
    private array $imported = [];

    /** @var array<string, string> lowercase trip type => stored spelling */
    private array $tripTypes;

    /** @var array<string, int> lowercase department code => id */
    private array $departments;

    /** @var array<string, int> lowercase registration => id; empty when the importer can't assign vehicles */
    private array $vehicles = [];

    private bool $canAssignVehicles;

    /** @var array<int, int> ids of the routes the importer can see */
    private array $routes;

    /** @var array<string, int> lowercase factory account id => id */
    private array $factories;

    public function __construct(private User $importer, private TripCreator $creator)
    {
        $this->trips = collect();

        $this->tripTypes = collect(explode(',', TripFormRequest::TRIP_TYPES))
            ->mapWithKeys(fn ($type) => [strtolower($type) => $type])
            ->all();

        $this->departments = self::lowercaseKeys(Department::pluck('id', 'code'));

        // Vehicles, routes and factories: only those in the importer's zones
        $this->canAssignVehicles = $importer->can('assign-vehicles');
        if ($this->canAssignVehicles) {
            $this->vehicles = self::lowercaseKeys(Vehicle::pluck('id', 'registration_number'));
        }
        $this->routes = VehicleRoute::pluck('id')->all();
        $this->factories = self::lowercaseKeys(Factory::pluck('id', 'account_id'));
    }

    /** Only the first sheet holds trips; the template's other sheets are help and code lists */
    public function sheets(): array
    {
        return [0 => $this];
    }

    public function prepareForValidation(array $data, int $index): array
    {
        $data = $this->trimColumns($data, self::COLUMNS);

        $data['scheduled_date'] = $this->toDate($data['scheduled_date']);
        $data['start_time'] = $this->toTime($data['start_time']);
        $data['end_time'] = $this->toTime($data['end_time']);
        $data['trip_type'] = $data['trip_type'] === null
            ? null
            : ($this->tripTypes[strtolower($data['trip_type'])] ?? $data['trip_type']);
        $data['priority'] = $data['priority'] === null ? null : strtolower($data['priority']);

        return $data;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'scheduled_date' => ['required', 'date_format:Y-m-d'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:*.start_time'],
            'trip_type' => ['required', function (string $attribute, mixed $value, Closure $fail) {
                if (! in_array($value, $this->tripTypes, true)) {
                    $fail("Trip type \"{$value}\" is not valid. Allowed: ".implode(', ', $this->tripTypes).'.');
                }
            }],
            'priority' => ['required', 'in:'.implode(',', self::PRIORITIES)],
            'department_code' => ['nullable', 'required_with:*.passenger_count', $this->knownCode($this->departments, 'department code')],
            'passenger_count' => ['nullable', 'integer', 'min:1', 'max:999'],
            'vehicle_registration' => ['nullable', function (string $attribute, mixed $value, Closure $fail) {
                // Ignored for people who can't assign vehicles, as on the trip form
                if ($this->canAssignVehicles && ! isset($this->vehicles[strtolower($value)])) {
                    $fail("Unknown vehicle \"{$value}\".");
                }
            }],
            'route_id' => ['nullable', 'integer', function (string $attribute, mixed $value, Closure $fail) {
                if (! in_array((int) $value, $this->routes, true)) {
                    $fail("Unknown route id \"{$value}\".");
                }
            }],
            'factory_ids' => ['nullable', function (string $attribute, mixed $value, Closure $fail) {
                $unknown = array_filter(
                    $this->listValues($value),
                    fn ($id) => ! isset($this->factories[strtolower($id)])
                );
                if ($unknown !== []) {
                    $fail('Unknown factory id "'.implode(', ', $unknown).'".');
                }
            }],
            'start_location' => ['nullable', 'string', 'max:255'],
            'end_location' => ['nullable', 'string', 'max:255'],
            'team_number' => ['nullable', 'string', 'max:100'],
            'description' => ['nullable', 'string'],
            'remarks' => ['nullable', 'string'],
            'notes' => ['nullable', 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function customValidationMessages(): array
    {
        return [
            'end_time.after' => 'end_time must be later than start_time.',
            'department_code.required_with' => 'department_code is required when passenger_count is set.',
            'scheduled_date.date_format' => 'scheduled_date must be a date like 2026-12-31.',
            'start_time.date_format' => 'start_time must be a time like 08:00.',
            'end_time.date_format' => 'end_time must be a time like 17:30.',
        ];
    }

    /**
     * One validated row (already through prepareForValidation). TripCreator
     * saves the trip itself, so nothing is returned for the importer to save.
     */
    public function model(array $data): null
    {
        $departmentId = $data['department_code'] ? $this->departments[strtolower($data['department_code'])] : null;

        try {
            $trip = $this->creator->create([
                'scheduled_date' => $data['scheduled_date'],
                'scheduled_start_time' => $data['start_time'],
                'scheduled_end_time' => $data['end_time'],
                'trip_type' => $data['trip_type'],
                'priority' => $data['priority'],
                'department_id' => $departmentId,
                'vehicle_id' => $data['vehicle_registration'] ? ($this->vehicles[strtolower($data['vehicle_registration'])] ?? null) : null,
                'vehicle_route_id' => $data['route_id'] ? (int) $data['route_id'] : null,
                'start_location' => $data['start_location'],
                'end_location' => $data['end_location'],
                'team_number' => $data['team_number'],
                'description' => $data['description'],
                'remarks' => $data['remarks'],
                'notes' => $data['notes'],
                'factory_ids' => array_values(array_unique(array_map(
                    fn ($id) => $this->factories[strtolower($id)],
                    $this->listValues($data['factory_ids'])
                ))),
                'department_slots' => $data['passenger_count']
                    ? [['department_id' => $departmentId, 'count' => (int) $data['passenger_count']]]
                    : [],
            ], $this->importer);

            $this->trips->push($trip);
            $this->imported[] = [
                'row' => $this->getRowNumber(),
                'status' => 'imported',
                'trip_id' => $trip->id,
                'trip_number' => $trip->trip_number,
                'errors' => [],
                'notes' => $data['vehicle_registration'] && ! $trip->vehicle_id
                    ? ["Vehicle {$data['vehicle_registration']} not set: you can't assign vehicles, so Logistics assigns one after approval."]
                    : [],
                'values' => $this->columnValues($data),
            ];
        } catch (ValidationException $e) {
            // Vehicle already booked at that time, or too small: skip the row
            foreach ($e->errors() as $field => $messages) {
                $column = ['vehicle_id' => 'vehicle_registration', 'passengers' => 'passenger_count'][$field] ?? $field;
                $this->onFailure(new Failure($this->getRowNumber(), $column, $messages, $data));
            }
        }

        return null;
    }

    /**
     * What happened to every row of the file, for the import report shown
     * after the upload: each row is "imported" (with its trip number) or
     * "skipped" (with every failing column and why), plus the values read.
     * $stopped is the reason when an unexpected error ended the import early.
     *
     * @return array<string, mixed>
     */
    public function report(string $fileName, ?string $stopped = null): array
    {
        $skipped = $this->failures()
            ->groupBy(fn (Failure $failure) => $failure->row())
            ->map(fn (Collection $failures, int $row) => [
                'row' => $row,
                'status' => 'skipped',
                'trip_id' => null,
                'trip_number' => null,
                'errors' => $failures->flatMap(fn (Failure $failure) => array_map(
                    fn (string $message) => ['column' => $failure->attribute(), 'message' => $message],
                    $failure->errors()
                ))->values()->all(),
                'notes' => [],
                'values' => $this->columnValues($failures->first()->values()),
            ])
            ->values();

        $rows = collect($this->imported)->concat($skipped)->sortBy('row')->values();

        return [
            'title' => 'Trip import report',
            'file_name' => $fileName,
            'stopped' => $stopped,
            'columns' => self::COLUMNS,
            'total_rows' => $rows->count(),
            'imported_count' => count($this->imported),
            'skipped_count' => $skipped->count(),
            'rows' => $rows->all(),
        ];
    }

    /**
     * The import columns of a row, as text (other columns, e.g. an "errors"
     * column left in a re-uploaded report, are dropped).
     *
     * @return array<string, string|null>
     */
    private function columnValues(array $data): array
    {
        return collect(self::COLUMNS)
            ->mapWithKeys(fn (string $column) => [$column => isset($data[$column]) && $data[$column] !== '' ? (string) $data[$column] : null])
            ->all();
    }

    /** "9245, 9312" => ['9245', '9312'] */
    private function listValues(?string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', (string) $value)), fn ($v) => $v !== ''));
    }

    /**
     * @param  array<string, int>  $codes  lowercase code => id
     */
    private function knownCode(array $codes, string $label): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($codes, $label) {
            if (! isset($codes[strtolower($value)])) {
                $fail("Unknown {$label} \"{$value}\".");
            }
        };
    }

    /**
     * @param  Collection<string, int>  $codes
     * @return array<string, int>
     */
    private static function lowercaseKeys(Collection $codes): array
    {
        return $codes->mapWithKeys(fn ($id, $code) => [strtolower((string) $code) => $id])->all();
    }
}

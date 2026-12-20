<?php

namespace App\Exports;

use App\Exports\Sheets\ReportArraySheet;
use App\Http\Requests\TripFormRequest;
use App\Imports\TripsImport;
use App\Models\Department;
use App\Models\Factory;
use App\Models\User;
use App\Models\Vehicle;
use App\Models\VehicleRoute;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

/**
 * The Excel file for TripsImport: an empty "Trips" sheet with the headers
 * (the only sheet imported), then instructions, example rows and the codes
 * the downloading user may use. The examples sit on their own sheet so an
 * untouched template imports nothing.
 */
class TripsImportTemplate implements WithMultipleSheets
{
    public function __construct(private User $user) {}

    public function sheets(): array
    {
        $canAssignVehicles = $this->user->can('assign-vehicles');
        $departments = Department::where('is_active', true)->orderBy('code')->get(['code', 'name']);
        $routes = VehicleRoute::orderBy('id')->get(['id', 'name']);
        $factories = Factory::orderBy('account_id')->get(['account_id', 'name']);

        $sheets = [
            new class('Trips', [TripsImport::COLUMNS], [1]) extends ReportArraySheet implements WithColumnFormatting
            {
                // Dates, times and codes stay as typed (no 08:00 => 0.333, no lost leading zeros)
                public function columnFormats(): array
                {
                    return [
                        'A2:C1000' => NumberFormat::FORMAT_TEXT,
                        'F2:F1000' => NumberFormat::FORMAT_TEXT,
                        'H2:H1000' => NumberFormat::FORMAT_TEXT,
                        'J2:J1000' => NumberFormat::FORMAT_TEXT,
                    ];
                }
            },
            new ReportArraySheet('Instructions', $this->instructions($canAssignVehicles), [1]),
            new ReportArraySheet('Examples', $this->examples($departments, $routes, $factories, $canAssignVehicles), [1]),
            new ReportArraySheet('Trip Types', [
                ['trip_type'],
                ...array_map(fn ($type) => [$type], explode(',', TripFormRequest::TRIP_TYPES)),
            ], [1]),
            new ReportArraySheet('Departments', [
                ['department_code', 'name'],
                ...$departments->map(fn ($department) => [$department->code, $department->name]),
            ], [1]),
        ];

        if ($canAssignVehicles) {
            $sheets[] = new ReportArraySheet('Vehicles', [
                ['vehicle_registration', 'brand', 'model', 'capacity'],
                ...Vehicle::where('is_active', true)->orderBy('registration_number')
                    ->get(['registration_number', 'brand', 'model', 'capacity'])
                    ->map(fn ($vehicle) => [$vehicle->registration_number, $vehicle->brand, $vehicle->model, $vehicle->capacity]),
            ], [1]);
        }

        $sheets[] = new ReportArraySheet('Routes', [
            ['route_id', 'name'],
            ...$routes->map(fn ($route) => [$route->id, $route->name]),
        ], [1]);
        $sheets[] = new ReportArraySheet('Factories', [
            ['factory_id', 'name'],
            ...$factories->map(fn ($factory) => [$factory->account_id, $factory->name]),
        ], [1]);

        return $sheets;
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function instructions(bool $canAssignVehicles): array
    {
        return [
            ['column', 'required', 'what to enter'],
            ['scheduled_date', 'yes', 'Date of the trip: 2026-12-31 (31/12/2026 also works)'],
            ['start_time', 'yes', 'Start time, 24-hour: 08:00'],
            ['end_time', 'yes', 'End time, later than start_time: 17:30'],
            ['trip_type', 'yes', 'One value from the "Trip Types" sheet'],
            ['priority', 'yes', implode(', ', TripsImport::PRIORITIES)],
            ['department_code', 'with passenger_count', 'Code from the "Departments" sheet'],
            ['passenger_count', 'no', 'Number of people travelling, 1 to 999'],
            ['vehicle_registration', 'no', $canAssignVehicles
                ? 'Registration from the "Vehicles" sheet. The vehicle must be free at that time and have enough seats (pick-up and drop-off trips are not seat-checked).'
                : 'Leave blank: Logistics assigns the vehicle after approval.'],
            ['route_id', 'no', 'Number from the "Routes" sheet'],
            ['factory_ids', 'no', 'Factory ids from the "Factories" sheet, separated by commas: 9245, 9312'],
            ['start_location', 'no', 'Where the trip starts'],
            ['end_location', 'no', 'Where the trip goes'],
            ['team_number', 'no', 'Team or group reference'],
            ['description', 'no', 'Purpose of the trip'],
            ['remarks', 'no', 'Any remarks'],
            ['notes', 'no', 'Any notes'],
            [],
            ['Fill in the "Trips" sheet only: one row per trip. Every trip is saved as Pending, requested by you, and goes through normal approval.'],
            ['Rows with mistakes are skipped and listed after the upload; the other rows are still imported. Fix the listed rows and upload only those again.'],
        ];
    }

    /**
     * Example rows using codes that exist, so they can be copied into the
     * Trips sheet as a starting point.
     */
    private function examples($departments, $routes, $factories, bool $canAssignVehicles): array
    {
        $department = fn (int $i) => $departments->get($i)?->code ?? $departments->first()?->code;
        $factoryIds = $factories->take(2)->pluck('account_id');
        $date = fn (int $days) => today()->addDays($days)->toDateString();
        $vehicle = $canAssignVehicles ? Vehicle::where('is_active', true)->orderBy('registration_number')->value('registration_number') : null;

        return [
            TripsImport::COLUMNS,
            [$date(7), '08:00', '17:00', 'inspection', 'high', $department(0), 4, $vehicle, null, $factoryIds->first(), 'Head Office', 'Factory visit', 'T-01', 'Quarterly factory audit', null, 'Bring safety gear'],
            [$date(7), '07:00', '08:30', 'pick-up', 'medium', $department(1), 25, null, $routes->first()?->id, null, 'Mirpur 10', 'Head Office', null, 'Morning shift pick-up', null, null],
            [$date(8), '10:00', '13:00', 'training', 'low', $department(2), 6, null, null, $factoryIds->implode(', '), 'Head Office', 'Training Centre', 'TR-2', 'Fire safety training', 'Two factories', null],
            [$date(9), '14:00', '16:00', 'officials', 'urgent', null, null, null, null, null, 'Head Office', 'Airport', null, 'Guest pick-up from the airport', null, null],
        ];
    }
}

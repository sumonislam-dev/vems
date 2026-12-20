<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\TripFormRequest;
use App\Models\Department;
use App\Models\Factory;
use App\Models\Logistics;
use App\Models\User;
use App\Models\UserGroup;
use App\Models\Vehicle;
use App\Models\VehicleRoute;
use App\Services\TripDayAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * The choices for the trip request form in the mobile app: the same lists
 * the web form gets (TripController::create()), shaped for the app.
 * Routes, vehicles and employees are limited to the user's zone, as on the
 * web.
 *
 * Employees are not sent as one long list: the app searches them with
 * passengers().
 */
class TripOptionsController extends Controller
{
    /** Most employees one passenger search returns */
    private const MAX_PASSENGER_RESULTS = 50;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $canAssignVehicle = $user->can('assign-vehicles');

        return response()->json([
            'data' => [
                'trip_types' => collect(TripFormRequest::TRIP_TYPE_LABELS)
                    ->map(fn (string $label, string $value) => [
                        'value' => $value,
                        'label' => $label,
                        'counts_attendance' => TripDayAttendance::countsTripType($value),
                    ])
                    ->values(),
                'priorities' => collect(TripFormRequest::PRIORITIES)
                    ->map(fn (string $value) => ['value' => $value, 'label' => ucfirst($value)]),
                'default_department_id' => $user->department_id,
                'departments' => Department::where('is_active', true)
                    ->orderBy('name')
                    ->get(['id', 'name']),
                'routes' => VehicleRoute::with('routeStops.stop')
                    ->orderBy('name')
                    ->get()
                    ->map(fn (VehicleRoute $route) => [
                        'id' => $route->id,
                        'name' => $route->name,
                        'stops' => $route->routeStops
                            ->filter(fn ($routeStop) => $routeStop->stop)
                            ->sortBy('stop_order')
                            ->map(fn ($routeStop) => [
                                'id' => $routeStop->stop->id,
                                'name' => $routeStop->stop->name,
                                'order' => $routeStop->stop_order,
                            ])
                            ->values(),
                    ]),
                'factories' => Factory::where('status', 'active')
                    ->orderBy('name')
                    ->get(['id', 'name', 'account_id', 'city']),
                'logistics' => Logistics::active()
                    ->orderBy('name')
                    ->get(['id', 'name']),
                'user_groups' => UserGroup::active()
                    ->with(['users' => fn ($q) => $q->where('status', 'active')->orderBy('name'), 'users.department:id,name'])
                    ->orderBy('name')
                    ->get()
                    ->map(fn (UserGroup $group) => [
                        'id' => $group->id,
                        'name' => $group->name,
                        'users' => $group->users->map(fn (User $member) => self::person($member))->values(),
                    ]),
                // Only Logistics picks a vehicle up front; other requests get one after approval
                'can_assign_vehicle' => $canAssignVehicle,
                'vehicles' => $canAssignVehicle
                    ? Vehicle::with('driver:id,name')
                        ->where('is_active', true)
                        ->orderBy('registration_number')
                        ->get(['id', 'registration_number', 'brand', 'model', 'capacity', 'driver_id'])
                        ->map(fn (Vehicle $vehicle) => [
                            'id' => $vehicle->id,
                            'registration_number' => $vehicle->registration_number,
                            'name' => trim("{$vehicle->brand} {$vehicle->model}"),
                            'capacity' => $vehicle->capacity,
                            'driver' => $vehicle->driver ? ['id' => $vehicle->driver->id, 'name' => $vehicle->driver->name] : null,
                        ])
                    : [],
            ],
        ]);
    }

    /**
     * Active employees to add as passengers, by name or employee ID.
     * ?search= (optional), ?limit= (max 50, default 20).
     */
    public function passengers(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'search' => 'nullable|string|max:100',
            'limit' => 'nullable|integer|min:1|max:'.self::MAX_PASSENGER_RESULTS,
        ]);
        $search = trim($validated['search'] ?? '');

        $people = User::with('department:id,name')
            ->where('status', 'active')
            ->when($search !== '', fn ($q) => $q->where(fn ($q) => $q
                ->where('name', 'like', "%{$search}%")
                ->orWhere('employee_id', 'like', "%{$search}%")))
            ->orderBy('name')
            ->limit($validated['limit'] ?? 20)
            ->get(['id', 'name', 'employee_id', 'department_id']);

        return response()->json([
            'data' => $people->map(fn (User $person) => self::person($person))->values(),
        ]);
    }

    /** @return array{id: int, name: string, employee_id: ?string, department: ?string} */
    private static function person(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'employee_id' => $user->employee_id,
            'department' => $user->relationLoaded('department') ? $user->department?->name : null,
        ];
    }
}

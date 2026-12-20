<?php

namespace App\Services\VehicleTracking;

use App\Enums\TripStatus;
use App\Models\Stop;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Current position of the vehicle on a trip, for the people on that trip
 * (docs/MOBILE_APP_PLAN.md §4A.7). Only the current position, the route and
 * its stops are shared. The trail stays with the transport team.
 *
 * Used by the web (TripVehicleLocationController) and the mobile API, which
 * both return forUser()'s array as JSON unchanged.
 */
class TripVehicleLocationService
{
    /** Position is shown from this long before the scheduled start */
    public const WINDOW_BEFORE_MINUTES = 30;

    /**
     * Either ['available' => true, 'vehicle', 'position', 'stops', 'generated_at'],
     * or ['available' => false, 'reason', 'message'] (plus 'opens_at' when the
     * window hasn't opened yet).
     *
     * @throws ModelNotFoundException when the user can't see the trip
     */
    public function forUser(int $tripId, User $user): array
    {
        // Trip visibility (requester, passenger, or the vehicle's driver) is checked
        // by the scope; anyone else gets a 404.
        $trip = Trip::query()
            ->visibleTo($user)
            ->with(['vehicleRoute.routeStops' => fn ($q) => $q->orderBy('stop_order')])
            ->findOrFail($tripId);

        // Vehicles and stops are zoned, but the trip itself is what grants access, so
        // the zone scope is skipped to let someone in another zone see their trip's vehicle.
        $vehicle = $trip->vehicle_id
            ? Vehicle::withoutGlobalScopes()->find($trip->vehicle_id)
            : null;

        if (! $vehicle) {
            return $this->unavailable('no_vehicle', 'No vehicle has been assigned to this trip yet.');
        }

        if (in_array($trip->status, [TripStatus::Pending->value], true)) {
            return $this->unavailable('not_approved', 'The trip has not been approved yet.');
        }

        if (! in_array($trip->status, [TripStatus::Approved->value, TripStatus::Assigned->value, TripStatus::InProgress->value], true)) {
            return $this->unavailable('trip_closed', 'This trip is no longer running.');
        }

        $start = Carbon::parse(Carbon::parse($trip->scheduled_date)->format('Y-m-d').' '.$trip->scheduled_start_time, config('app.timezone'));
        $opensAt = $start->copy()->subMinutes(self::WINDOW_BEFORE_MINUTES);

        if (now()->lt($opensAt)) {
            return [
                'available' => false,
                'reason' => 'not_started_yet',
                'message' => 'The vehicle position will show from '.$opensAt->format('H:i').' on the trip day.',
                'opens_at' => $opensAt->toIso8601String(),
            ];
        }

        if ($vehicle->last_location_at === null) {
            return $this->unavailable('no_position', 'No position has been received for this vehicle yet.');
        }

        $stops = $trip->vehicleRoute?->routeStops->map(function ($routeStop) {
            $stop = Stop::withoutGlobalScopes()->find($routeStop->stop_id);

            return $stop ? [
                'name' => $stop->name,
                'latitude' => (float) $stop->latitude,
                'longitude' => (float) $stop->longitude,
            ] : null;
        })->filter()->values() ?? collect();

        return [
            'available' => true,
            'vehicle' => [
                'registration_number' => $vehicle->registration_number,
                'name' => trim($vehicle->brand.' '.$vehicle->model),
            ],
            'position' => [
                'latitude' => (float) $vehicle->last_latitude,
                'longitude' => (float) $vehicle->last_longitude,
                'speed_kmh' => $vehicle->last_speed_kmh !== null ? (float) $vehicle->last_speed_kmh : null,
                'last_location_at' => $vehicle->last_location_at->toIso8601String(),
                'is_stale' => $vehicle->last_location_at->lt(now()->subMinutes(Vehicle::LOCATION_STALE_AFTER_MINUTES)),
            ],
            'stops' => $stops,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    private function unavailable(string $reason, string $message): array
    {
        return [
            'available' => false,
            'reason' => $reason,
            'message' => $message,
        ];
    }
}

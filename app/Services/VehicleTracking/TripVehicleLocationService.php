<?php

namespace App\Services\VehicleTracking;

use App\Enums\TripStatus;
use App\Models\Stop;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Database\Eloquent\ModelNotFoundException;

/**
 * Current position of the vehicle on a trip, for the people on that trip
 * (docs/MOBILE_APP_PLAN.md §4A.7): its passengers and its driver, and only
 * while the trip is in progress. Only the current position, the route and
 * its stops are shared. The trail stays with the transport team, who see
 * every vehicle on the fleet map instead.
 *
 * Used by the web (TripVehicleLocationController) and the mobile API, which
 * both return forUser()'s array as JSON unchanged. mayTrack() fills the
 * app's `actions.can_track_vehicle`, so its map button matches.
 */
class TripVehicleLocationService
{
    /**
     * Either ['available' => true, 'vehicle', 'position', 'stops', 'generated_at'],
     * or ['available' => false, 'reason', 'message'].
     *
     * @throws ModelNotFoundException when the user can't see the trip
     */
    public function forUser(int $tripId, User $user): array
    {
        // Seeing the trip at all (requester, passenger, driver, staff) is checked by
        // the scope; anyone else gets a 404.
        $trip = Trip::query()
            ->visibleTo($user)
            ->with(['vehicleRoute.routeStops' => fn ($q) => $q->orderBy('stop_order')])
            ->findOrFail($tripId);

        // Vehicles and stops are zoned, but the trip itself is what grants access, so
        // the zone scope is skipped to let someone in another zone see their trip's vehicle.
        $vehicle = $trip->vehicle_id
            ? Vehicle::withoutGlobalScopes()->find($trip->vehicle_id)
            : null;

        if (! $this->isOnTrip($trip, $user, $vehicle)) {
            return $this->unavailable('not_on_trip', 'Only the people on this trip can see where its vehicle is.');
        }

        if (! $vehicle) {
            return $this->unavailable('no_vehicle', 'No vehicle has been assigned to this trip yet.');
        }

        if (in_array($trip->status, TripStatus::dropped(), true) || $trip->status === TripStatus::Completed->value) {
            return $this->unavailable('trip_closed', 'This trip is no longer running.');
        }

        if ($trip->status !== TripStatus::InProgress->value) {
            return $this->unavailable('not_started', 'The vehicle shows on the map once the trip has started.');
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

    /**
     * Whether $user may see the trip's vehicle right now: on the trip, with
     * track-trip-vehicle, and the trip in progress with a vehicle.
     */
    public function mayTrack(Trip $trip, User $user): bool
    {
        return $user->can('track-trip-vehicle')
            && $trip->status === TripStatus::InProgress->value
            && $trip->vehicle_id !== null
            && $this->isOnTrip($trip, $user);
    }

    /** A passenger on the trip, or the driver of its vehicle */
    public function isOnTrip(Trip $trip, User $user, ?Vehicle $vehicle = null): bool
    {
        $isPassenger = $trip->relationLoaded('passengers')
            ? $trip->passengers->contains('user_id', $user->id)
            : $trip->passengers()->where('user_id', $user->id)->exists();

        if ($isPassenger) {
            return true;
        }

        if ($trip->vehicle_id === null) {
            return false;
        }

        $driverId = $vehicle?->driver_id
            ?? ($trip->relationLoaded('vehicle')
                ? $trip->vehicle?->driver_id
                : Vehicle::withoutGlobalScopes()->whereKey($trip->vehicle_id)->value('driver_id'));

        return $driverId !== null && (int) $driverId === $user->id;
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

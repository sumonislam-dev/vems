<?php

namespace App\Services;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Models\User;

/**
 * Today's trips for the attendance banner, in start-time order: one row per
 * trip the user rides (passenger row) or drives (driver row, via their
 * vehicle). Each row carries the one action that applies right now:
 * check_in / check_out for a passenger, start for the driver, or none.
 *
 * Finished trips are hidden once a later trip is listed, so only the last
 * row can stay as "done today".
 */
class TodayTripRows
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function for(User $user): array
    {
        $trips = Trip::query()
            ->whereDate('scheduled_date', today()->toDateString())
            ->whereIn('status', [
                TripStatus::Approved->value,
                TripStatus::Assigned->value,
                TripStatus::InProgress->value,
                TripStatus::Completed->value,
            ])
            ->where(fn ($q) => $q->whereHas('passengers', fn ($pq) => $pq->where('user_id', $user->id))
                ->orWhereHas('vehicle', fn ($vq) => $vq->where('driver_id', $user->id)))
            ->with([
                'passengers' => fn ($q) => $q->where('user_id', $user->id)
                    ->with(['pickupStop:id,name', 'dropoffStop:id,name']),
                'vehicle:id,driver_id',
            ])
            ->orderBy('scheduled_start_time')
            ->get(['id', 'trip_number', 'scheduled_start_time', 'trip_type', 'status', 'vehicle_id']);

        $canStart = $user->can('check-in-trips');

        $rows = $trips->map(function (Trip $trip) use ($user, $canStart) {
            $status = $trip->status;
            $isDriver = $trip->vehicle?->driver_id === $user->id;
            $passenger = $trip->passengers->first();

            $row = [
                'trip_id' => $trip->id,
                'trip_number' => $trip->trip_number,
                'trip_type' => $trip->trip_type,
                'start_time' => substr((string) $trip->scheduled_start_time, 0, 5),
                'trip_status' => $status,
                'role' => ($isDriver || ! $passenger) ? 'driver' : 'passenger',
                'passenger_id' => null,
                'stage' => null,
                'stop_name' => null,
                'action' => null,
                'done' => $status === TripStatus::Completed->value,
            ];

            // Driver row wins if the user drives this trip, even if they're also listed as a passenger
            if ($row['role'] === 'driver') {
                $row['action'] = $canStart && in_array($status, TripStatus::upcoming(), true) ? 'start' : null;

                return $row;
            }

            $isPickup = in_array($passenger->status, ['pending', 'no_show'], true);
            $row['passenger_id'] = $passenger->id;
            $row['stage'] = $isPickup ? 'pickup' : 'dropoff';
            $row['stop_name'] = $isPickup ? $passenger->pickupStop?->name : $passenger->dropoffStop?->name;
            $row['done'] = $row['done'] || $passenger->status === 'completed';

            // Check-in opens only once the trip has started; boarding opens the day
            if ($status === TripStatus::InProgress->value) {
                $row['action'] = $isPickup ? 'check_in' : ($passenger->status === 'boarded' ? 'check_out' : null);
            }

            return $row;
        })->values();

        $visible = $rows
            ->filter(fn (array $row, int $index) => ! $row['done'] || $index === $rows->count() - 1)
            ->values();

        // The current trip: the first open trip with an action now, else the first open trip
        $current = $visible->search(fn (array $row) => ! $row['done'] && $row['action'] !== null);
        if ($current === false) {
            $current = $visible->search(fn (array $row) => ! $row['done']);
        }

        return $visible
            ->map(fn (array $row, int $index) => array_merge($row, [
                'state' => match (true) {
                    $row['done'] => 'done',
                    $index === $current => 'current',
                    default => 'upcoming',
                },
            ]))
            ->values()
            ->all();
    }
}

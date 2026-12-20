<?php

namespace App\Services;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Models\User;
use App\Models\Vehicle;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates trip requests and holds the vehicle rules every trip write
 * shares (booking overlap, seat capacity). Used by the trip form
 * (TripController) and the Excel import (TripsImport), so both save the
 * same thing.
 */
class TripCreator
{
    /**
     * Trip types that ferry more people than the vehicle's named seats
     * (e.g. a pick-up/drop-off run covering a whole shift) are exempt from
     * the seat-capacity check.
     */
    public const CAPACITY_EXEMPT_TRIP_TYPES = ['pick-up', 'drop-off'];

    /**
     * Save one pending trip request from validated form-shaped data
     * (TripFormRequest fields), with its passengers, factories, department
     * headcount and logistics. The caller sends the notifications.
     *
     * @throws ValidationException when the vehicle is booked or too small
     */
    public function create(array $validated, User $requester): Trip
    {
        // schedule_type has no form field of its own; every trip_type value
        // is also a valid schedule_type, so mirror it there for the reports
        // and dashboard widgets that group by schedule_type.
        $validated['schedule_type'] = $validated['trip_type'];

        $validated['vehicle_id'] = $this->requestedVehicle($validated, $requester);
        if ($validated['vehicle_id']) {
            $this->assertVehicleAvailable(
                $validated['vehicle_id'],
                $validated['scheduled_date'],
                $validated['scheduled_start_time'],
                $validated['scheduled_end_time']
            );
            $this->assertVehicleCapacity(
                $validated['vehicle_id'],
                count($validated['passengers'] ?? []),
                $validated['trip_type'] ?? null,
                $this->departmentHeadcount($validated)
            );
        }

        return DB::transaction(function () use ($validated, $requester) {
            $trip = Trip::create(
                collect($validated)
                    ->except(['passengers', 'factory_ids', 'department_slots', 'logistics_ids'])
                    ->merge(['requested_by' => $requester->id, 'status' => TripStatus::Pending->value])
                    ->toArray()
            );

            $this->attachRelations($trip, $validated);

            return $trip;
        });
    }

    /**
     * Passengers, factories, department headcount slots and logistics
     * coordinators of a newly created trip.
     */
    public function attachRelations(Trip $trip, array $validated): void
    {
        foreach ($validated['passengers'] ?? [] as $passenger) {
            $trip->passengers()->create($passenger);
        }

        if (! empty($validated['factory_ids'])) {
            $trip->factories()->sync($validated['factory_ids']);
        }

        if (! empty($validated['department_slots'])) {
            $trip->departments()->sync(
                collect($validated['department_slots'])
                    ->keyBy('department_id')
                    ->map(fn ($slot) => ['count' => $slot['count']])
                    ->toArray()
            );
        }

        if (! empty($validated['logistics_ids'])) {
            $trip->logistics()->sync($validated['logistics_ids']);
        }
    }

    /**
     * The vehicle a new trip request may carry: only people who assign
     * vehicles (Logistics) pick one up front; anyone else's request is saved
     * without a vehicle for Logistics to assign after approval.
     */
    public function requestedVehicle(array $validated, User $requester): ?int
    {
        return $requester->can('assign-vehicles') && ! empty($validated['vehicle_id'])
            ? (int) $validated['vehicle_id']
            : null;
    }

    /**
     * Refuse to book a vehicle onto two overlapping trips the same day.
     * "Overlap" = same vehicle, same date, not cancelled/rejected, and the
     * scheduled time windows intersect. $excludeTripId lets an update ignore
     * the trip's own existing row.
     *
     * @throws ValidationException
     */
    public function assertVehicleAvailable(int $vehicleId, string $date, string $startTime, string $endTime, ?int $excludeTripId = null): void
    {
        $conflict = Trip::where('vehicle_id', $vehicleId)
            ->where('scheduled_date', $date)
            ->whereNotIn('status', TripStatus::valuesOf(TripStatus::Cancelled, TripStatus::Rejected))
            ->when($excludeTripId, fn ($q) => $q->where('id', '!=', $excludeTripId))
            ->where('scheduled_start_time', '<', $endTime)
            ->where('scheduled_end_time', '>', $startTime)
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'vehicle_id' => "This vehicle is already booked on an overlapping trip on {$date}.",
            ]);
        }
    }

    /**
     * Refuse to seat more riders than the vehicle has capacity for. Riders
     * are named passengers plus department headcount slots — both occupy
     * real seats on the vehicle, just entered two different ways. Vehicles
     * with no capacity on file are left unchecked.
     *
     * @throws ValidationException
     */
    public function assertVehicleCapacity(int $vehicleId, int $passengerCount, ?string $tripType = null, int $departmentHeadcount = 0): void
    {
        $riderCount = $passengerCount + $departmentHeadcount;

        if ($riderCount === 0) {
            return;
        }

        if (in_array($tripType, self::CAPACITY_EXEMPT_TRIP_TYPES, true)) {
            return;
        }

        $capacity = Vehicle::whereKey($vehicleId)->value('capacity');

        if ($capacity !== null && $riderCount > $capacity) {
            throw ValidationException::withMessages([
                'passengers' => "This vehicle seats {$capacity}, but {$riderCount} riders were selected ({$passengerCount} passengers, {$departmentHeadcount} department headcount).",
            ]);
        }
    }

    /** Sum of department_slots counts submitted on the request, if any. */
    public function departmentHeadcount(array $validated): int
    {
        return array_sum(array_column($validated['department_slots'] ?? [], 'count'));
    }
}

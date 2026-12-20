<?php

namespace App\Services;

use App\Enums\TripStatus;
use App\Exceptions\TripActionException;
use App\Models\Trip;
use App\Models\TripRecurringGroup;
use App\Models\User;
use App\Notifications\TripStatusUpdated;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The rules for changing a trip's status: approve, reject, start, complete,
 * cancel. The web (TripStateController) and the mobile API both call this
 * class, so a rule changed here applies to both.
 *
 * Each method checks who may act (403), validates the input it is given
 * (ValidationException), and throws TripActionException when the business
 * rules refuse the action. It never builds an HTTP response.
 */
class TripStateService
{
    /** Longest believable single trip; a bigger odometer jump is almost certainly a typo */
    public const MAX_TRIP_KM = 3000;

    public const CANCELLATION_REASONS = 'passenger_no_show,vehicle_breakdown,driver_unavailable,route_blocked,weather_conditions,emergency,other';

    public function __construct(private TripNotifier $notifier) {}

    /**
     * @throws TripActionException
     */
    public function approve(Trip $trip, User $actor): void
    {
        abort_unless($actor->canApproveTrip($trip), 403);

        if (! $trip->canTransitionTo(TripStatus::Approved)) {
            throw new TripActionException('Trip cannot be approved in current status.');
        }

        $trip->transitionTo(TripStatus::Approved, ['approved_by' => $actor->id, 'approved_at' => now()]);
        $trip->requester?->notify(new TripStatusUpdated($trip, TripStatus::Approved->value));
        $this->notifier->needVehicles(collect([$trip]));
    }

    /**
     * Approve every trip given that is still pending and that the actor may
     * approve. Trips approved, rejected, etc. by someone else in the meantime
     * are skipped, not an error.
     *
     * @return Collection<int, Trip> the trips that were approved
     *
     * @throws ValidationException
     */
    public function bulkApprove(array $input, User $actor): Collection
    {
        $validated = Validator::make($input, [
            'trip_ids' => 'required|array|min:1|max:100',
            'trip_ids.*' => 'integer|exists:trips,id',
        ])->validate();

        $approved = collect();

        DB::transaction(function () use ($validated, $approved, $actor) {
            $trips = Trip::whereIn('id', $validated['trip_ids'])->lockForUpdate()->get();

            foreach ($trips as $trip) {
                // A department head only approves their own departments' trips
                if ($actor->canApproveTrip($trip) && $trip->transitionTo(TripStatus::Approved, ['approved_by' => $actor->id, 'approved_at' => now()])) {
                    $approved->push($trip);
                    $trip->requester?->notify(new TripStatusUpdated($trip, TripStatus::Approved->value));
                }
            }
        });

        $this->notifier->needVehicles($approved);

        return $approved;
    }

    /**
     * @throws TripActionException
     * @throws ValidationException
     */
    public function reject(Trip $trip, User $actor, array $input): void
    {
        abort_unless($actor->canRejectTrip($trip), 403);

        if (! $trip->canTransitionTo(TripStatus::Rejected)) {
            throw new TripActionException('Trip cannot be rejected in current status.');
        }

        $validated = Validator::make($input, [
            'rejection_reason' => 'required|string',
        ])->validate();

        $trip->transitionTo(TripStatus::Rejected, ['rejection_reason' => $validated['rejection_reason']]);
        $trip->requester?->notify(new TripStatusUpdated($trip, TripStatus::Rejected->value));
    }

    /**
     * @throws TripActionException
     * @throws ValidationException
     */
    public function start(Trip $trip, User $actor, array $input): void
    {
        $this->authorizeStartOrComplete($trip, $actor, complete: false);

        if (! $trip->canTransitionTo(TripStatus::InProgress)) {
            throw new TripActionException('Trip cannot be started in current status.');
        }

        if (! $trip->vehicle_id) {
            throw new TripActionException('Assign a vehicle before starting the trip.');
        }

        // Optional, but if entered it can't be below the vehicle's last recorded reading (catches typos)
        $lastReading = (float) Trip::where('vehicle_id', $trip->vehicle_id)
            ->whereKeyNot($trip->id)
            ->max('odometer_end');

        $validated = Validator::make($input, [
            'odometer_start' => 'nullable|numeric|min:'.$lastReading,
        ], [
            'odometer_start.min' => "The reading can't be below this vehicle's last recorded reading (".number_format($lastReading).' km).',
        ])->validate();

        // A vehicle runs one trip at a time. Lock its row so two starts
        // sent together can't both find it free.
        $busyWith = DB::transaction(function () use ($trip, $validated) {
            DB::table('vehicles')->where('id', $trip->vehicle_id)->lockForUpdate()->first();

            if ($busyWith = $trip->vehicleBusyWith()) {
                return $busyWith;
            }

            $trip->startTrip($validated['odometer_start'] ?? null);

            return null;
        });

        if ($busyWith) {
            throw new TripActionException("This vehicle is still on trip {$busyWith->trip_number}, which is in progress. Complete or cancel it before starting this trip.");
        }
    }

    /**
     * @throws TripActionException
     * @throws ValidationException
     */
    public function complete(Trip $trip, User $actor, array $input): void
    {
        $this->authorizeStartOrComplete($trip, $actor, complete: true);

        if (! $trip->canTransitionTo(TripStatus::Completed)) {
            throw new TripActionException('Trip cannot be completed in current status.');
        }

        // Optional; when there is a start reading, the end must be within one believable trip of it
        $odometerEnd = ['nullable', 'numeric', 'min:'.($trip->odometer_start ?? 0)];
        if ($trip->odometer_start !== null) {
            $odometerEnd[] = 'max:'.($trip->odometer_start + self::MAX_TRIP_KM);
        }

        $validated = Validator::make($input, [
            'odometer_end' => $odometerEnd,
            'fuel_consumed' => 'nullable|numeric|min:0|max:2000',
            'fuel_cost' => 'nullable|numeric|min:0|max:1000000',
            'other_costs' => 'nullable|numeric|min:0|max:1000000',
            'notes' => 'nullable|string',
        ], [
            'odometer_end.min' => "The end reading can't be below the start reading.",
            'odometer_end.max' => 'That is more than '.number_format(self::MAX_TRIP_KM).' km for one trip. Please check the reading.',
        ])->validate();

        $this->dropBoardedPassengers($trip, $actor->id);
        $trip->completeTrip($validated);
    }

    /**
     * @throws TripActionException
     * @throws ValidationException
     */
    public function cancel(Trip $trip, User $actor, array $input): void
    {
        abort_unless($actor->can('edit-trips'), 403);

        if (! $trip->canTransitionTo(TripStatus::Cancelled)) {
            throw new TripActionException('Trip cannot be cancelled in current status.');
        }

        $validated = $this->validateCancellation($input);

        $trip->cancel($validated['cancellation_reason'], $validated['cancellation_notes'] ?? null);
        $this->notifier->cancelled(collect([$trip]));
    }

    /**
     * Cancel every trip in a recurring series that can still be cancelled.
     * Trips already in progress, completed, cancelled or rejected are skipped.
     *
     * @return Collection<int, Trip> the trips that were cancelled
     *
     * @throws ValidationException
     */
    public function cancelSeries(TripRecurringGroup $group, User $actor, array $input): Collection
    {
        abort_unless($actor->can('edit-trips'), 403);

        $validated = $this->validateCancellation($input);
        $cancelled = collect();

        DB::transaction(function () use ($group, $validated, $cancelled) {
            $trips = $group->trips()->lockForUpdate()->get();

            foreach ($trips as $trip) {
                if ($trip->cancel($validated['cancellation_reason'], $validated['cancellation_notes'] ?? null)) {
                    $cancelled->push($trip);
                }
            }
        });

        $this->notifier->cancelled($cancelled);

        return $cancelled;
    }

    /**
     * Whether $actor may start (or, with $complete, complete) this trip at
     * all, whatever its status: anyone with edit-trips (managers/officers),
     * or the driver currently assigned to the trip's vehicle if their role
     * has check-in-trips (start) / check-out-trips (complete). They're the
     * one who knows when the trip departed/ended.
     */
    public function mayStartOrComplete(Trip $trip, User $actor, bool $complete = false): bool
    {
        $isAssignedDriver = $trip->vehicle && $trip->vehicle->driver_id === $actor->id;
        $driverPermission = $complete ? 'check-out-trips' : 'check-in-trips';

        return $actor->can('edit-trips') || ($isAssignedDriver && $actor->can($driverPermission));
    }

    private function authorizeStartOrComplete(Trip $trip, User $actor, bool $complete): void
    {
        abort_unless($this->mayStartOrComplete($trip, $actor, $complete), 403);
    }

    /**
     * Boarded passengers get off when the trip completes, so the next trip
     * boards them fresh when it starts.
     */
    private function dropBoardedPassengers(Trip $trip, ?int $actorId): void
    {
        $trip->passengers()
            ->where('status', 'boarded')
            ->get()
            ->each(fn ($passenger) => $passenger->markAsDropped([
                'source' => 'trip_complete',
                'actor_user_id' => $actorId,
            ]));
    }

    /**
     * @return array{cancellation_reason: string, cancellation_notes?: ?string}
     */
    private function validateCancellation(array $input): array
    {
        return Validator::make($input, [
            'cancellation_reason' => 'required|in:'.self::CANCELLATION_REASONS,
            'cancellation_notes' => 'nullable|string',
        ])->validate();
    }
}

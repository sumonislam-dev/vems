<?php

namespace App\Services;

use App\Enums\TripStatus;
use App\Exceptions\TripActionException;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\TripPassengerEvent;
use App\Models\User;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The rules for recording a passenger on a trip: check-in, check-out,
 * no-show, and correcting a recorded event. The web (TripPassengerController)
 * and the mobile API both call this class, so a rule changed here applies
 * to both.
 *
 * Each method checks who may act (403), that the passenger and event belong
 * to the trip (404), validates the input (ValidationException), and throws
 * TripActionException when the rules refuse the action. It never builds an
 * HTTP response.
 *
 * $context describes where the request came from, for the event record:
 * source ('web', 'mobile', ...), ip_address and user_agent.
 */
class PassengerAttendanceService
{
    /** Input accepted by check-in and check-out */
    private const CHECK_IN_OUT_RULES = [
        'event_time' => 'nullable|date',
        'stop_id' => 'nullable|exists:stops,id',
        'latitude' => 'required|numeric|between:-90,90',
        'longitude' => 'required|numeric|between:-180,180',
        'gps_accuracy_meters' => 'nullable|numeric|min:0',
        'area_name' => 'nullable|string|max:255',
        'device_id' => 'nullable|string|max:255',
        'idempotency_key' => 'nullable|string|max:255',
    ];

    /**
     * @throws TripActionException
     * @throws ValidationException
     */
    public function checkIn(Trip $trip, TripPassenger $passenger, User $actor, array $input, array $context = []): TripPassengerEvent
    {
        $this->authorizeCheckInOut($actor, $trip, $passenger);
        $this->ensurePassengerBelongsToTrip($trip, $passenger);
        $this->ensureTripAcceptsAttendance($trip);

        if ($previous = $this->alreadyRecorded($passenger, $input, 'check_in')) {
            return $previous;
        }

        // Attendance is recorded from the trip: check-in opens only when it has started
        if ($trip->status !== TripStatus::InProgress->value) {
            throw new TripActionException('Check-in opens when the trip starts.');
        }

        if (! in_array($passenger->status, ['pending', 'no_show'])) {
            throw new TripActionException('Passenger has already checked in.');
        }

        $validated = Validator::make($input, self::CHECK_IN_OUT_RULES)->validate();

        return $passenger->markAsBoarded($this->eventAttributes($passenger, $actor, $validated, 'check_in', $context));
    }

    /**
     * @throws TripActionException
     * @throws ValidationException
     */
    public function checkOut(Trip $trip, TripPassenger $passenger, User $actor, array $input, array $context = []): TripPassengerEvent
    {
        $this->authorizeCheckInOut($actor, $trip, $passenger);
        $this->ensurePassengerBelongsToTrip($trip, $passenger);
        $this->ensureTripAcceptsAttendance($trip);

        if ($previous = $this->alreadyRecorded($passenger, $input, 'check_out')) {
            return $previous;
        }

        if ($passenger->status !== 'boarded') {
            throw new TripActionException('Passenger must be checked in before checking out.');
        }

        $validated = Validator::make($input, self::CHECK_IN_OUT_RULES)->validate();

        return $passenger->markAsDropped($this->eventAttributes($passenger, $actor, $validated, 'check_out', $context));
    }

    /**
     * @throws ValidationException
     */
    public function markNoShow(Trip $trip, TripPassenger $passenger, User $actor, array $input, array $context = []): TripPassengerEvent
    {
        $this->authorizeAttendanceAction($actor, $trip);
        $this->ensurePassengerBelongsToTrip($trip, $passenger);
        $this->ensureTripAcceptsAttendance($trip);

        if ($previous = $this->alreadyRecorded($passenger, $input, 'no_show')) {
            return $previous;
        }

        $validated = Validator::make($input, [
            'event_time' => 'nullable|date',
            'area_name' => 'nullable|string|max:255',
            'device_id' => 'nullable|string|max:255',
            'idempotency_key' => 'nullable|string|max:255',
        ])->validate();

        return $passenger->markAsNoShow($this->eventAttributes($passenger, $actor, $validated, 'no_show', $context));
    }

    /**
     * @throws ValidationException
     */
    public function correctEvent(Trip $trip, TripPassenger $passenger, TripPassengerEvent $event, User $actor, array $input, array $context = []): TripPassengerEvent
    {
        $this->authorizeAttendanceAction($actor, $trip);
        $this->ensurePassengerBelongsToTrip($trip, $passenger);
        $this->ensureEventBelongsToPassenger($passenger, $event);

        $validated = Validator::make($input, [
            // Only the types the passenger's status follows (see TripPassenger::syncSnapshotFromEvents())
            'event_type' => 'required|in:check_in,check_out,no_show',
            'event_time' => 'required|date',
            'stop_id' => 'nullable|exists:stops,id',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'gps_accuracy_meters' => 'nullable|numeric|min:0',
            'area_name' => 'nullable|string|max:255',
            'device_id' => 'nullable|string|max:255',
            'reason' => 'required|string|max:1000',
        ])->validate();

        return $passenger->correctPassengerEvent($event, array_merge(
            $this->eventAttributes($passenger, $actor, $validated, $validated['event_type'], $context),
            [
                'event_type' => $validated['event_type'],
                'reason' => $validated['reason'],
                'source' => TripPassengerEvent::CORRECTION_SOURCE,
            ]
        ));
    }

    /**
     * Whether $user may record any passenger on this trip (check in, check
     * out, no-show, correct): users with edit-trips, or the driver assigned
     * to the trip's vehicle. Passengers recording themselves are separate,
     * see authorizeCheckInOut().
     */
    public function mayManage(User $user, Trip $trip): bool
    {
        return $user->can('edit-trips') || ($trip->vehicle && $trip->vehicle->driver_id === $user->id);
    }

    /**
     * A retry of an action that already went through: the same
     * idempotency_key was recorded for this passenger and event type. The
     * mobile app resends queued actions after a lost connection, so the
     * retry gets the original event back instead of "already checked in".
     */
    private function alreadyRecorded(TripPassenger $passenger, array $input, string $eventType): ?TripPassengerEvent
    {
        $key = $input['idempotency_key'] ?? null;

        if (! is_string($key) || $key === '') {
            return null;
        }

        return $passenger->passengerEvents()
            ->where('idempotency_key', $key)
            ->where('event_type', $eventType)
            ->first();
    }

    /**
     * The attributes stored on the passenger event. When no stop is given,
     * check-in defaults to the passenger's pickup stop and check-out to
     * their drop-off stop.
     */
    private function eventAttributes(TripPassenger $passenger, User $actor, array $validated, string $eventType, array $context): array
    {
        $defaultStopId = match ($eventType) {
            'check_in' => $passenger->pickup_stop_id,
            'check_out' => $passenger->dropoff_stop_id,
            default => null,
        };

        return [
            'event_time' => $validated['event_time'] ?? now(),
            'stop_id' => $validated['stop_id'] ?? $defaultStopId,
            'latitude' => $validated['latitude'] ?? null,
            'longitude' => $validated['longitude'] ?? null,
            'gps_accuracy_meters' => $validated['gps_accuracy_meters'] ?? null,
            'ip_address' => $context['ip_address'] ?? null,
            'area_name' => $validated['area_name'] ?? null,
            'source' => $context['source'] ?? 'web',
            'actor_user_id' => $actor->id,
            'device_id' => $validated['device_id'] ?? null,
            'idempotency_key' => $validated['idempotency_key'] ?? null,
            'metadata' => [
                'user_agent' => $context['user_agent'] ?? null,
            ],
        ];
    }

    /**
     * capture-passenger-attendance/correct-passenger-attendance are held broadly
     * (e.g. by every driver), so the permission alone doesn't stop a driver from
     * acting on a trip that isn't theirs. Restrict to: users with edit-trips
     * (managers/officers, who legitimately act on any trip) or the driver
     * currently assigned to the trip's vehicle.
     */
    private function authorizeAttendanceAction(User $user, Trip $trip): void
    {
        abort_unless($this->mayManage($user, $trip), 403);
    }

    /**
     * Check-in/out by staff (authorizeAttendanceAction()), or a passenger
     * checking in/out their own row. Self-service only while the trip is in
     * progress, so it can't be used to mark a trip that hasn't started.
     */
    private function authorizeCheckInOut(User $user, Trip $trip, TripPassenger $passenger): void
    {
        $isSelf = (int) $passenger->user_id === (int) $user->id;

        if ($isSelf && ! $this->mayManage($user, $trip) && $user->can('capture-own-trip-attendance')) {
            abort_unless($trip->status === TripStatus::InProgress->value, 403);

            return;
        }

        $this->authorizeAttendanceAction($user, $trip);
    }

    private function ensurePassengerBelongsToTrip(Trip $trip, TripPassenger $passenger): void
    {
        abort_unless((int) $passenger->trip_id === (int) $trip->id, 404);
    }

    private function ensureEventBelongsToPassenger(TripPassenger $passenger, TripPassengerEvent $event): void
    {
        abort_unless((int) $event->trip_passenger_id === (int) $passenger->id, 404);
    }

    private function ensureTripAcceptsAttendance(Trip $trip): void
    {
        if (in_array($trip->status, TripStatus::dropped(), true)) {
            abort(422, 'Attendance cannot be captured for rejected or cancelled trips.');
        }
    }
}

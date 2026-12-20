<?php

namespace App\Services;

use App\Enums\TripStatus;
use App\Exceptions\AttendanceActionException;
use App\Jobs\ResolveAttendanceEventLocation;
use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use App\Models\TripPassenger;
use App\Models\TripPassengerEvent;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The rules for a user's own attendance day: today's status, breaks, the day
 * check-out and the history. The web (AttendanceController, the dashboard
 * card) and the mobile API both call this class, so a rule changed here
 * applies to both.
 *
 * The day is not opened here: it opens when the user checks in on a counted
 * trip (TripDayAttendance, via PassengerAttendanceService::checkIn()).
 *
 * Each action checks the actor may act (403), validates the input
 * (ValidationException), and throws AttendanceActionException when the rules
 * refuse it. It never builds an HTTP response. A repeated idempotency_key
 * returns the event already recorded (the app's offline retry).
 *
 * $context describes where the request came from: ip_address.
 */
class AttendanceService
{
    /** Input accepted by break start and break end */
    private const BREAK_RULES = [
        'latitude' => 'required|numeric|between:-90,90',
        'longitude' => 'required|numeric|between:-180,180',
        'idempotency_key' => 'nullable|string|max:255',
    ];

    /** Input accepted by the day check-out */
    private const CHECK_OUT_RULES = [
        'latitude' => 'required|numeric|between:-90,90',
        'longitude' => 'required|numeric|between:-180,180',
        'gps_accuracy_meters' => 'nullable|numeric|min:0',
        'device_id' => 'nullable|string|max:255',
        'idempotency_key' => 'nullable|string|max:255',
        'factory_id' => 'nullable|exists:factories,id',
        'location_name' => 'nullable|string|max:255',
    ];

    /** Days of history shown on the attendance page */
    public const HISTORY_DAYS = 30;

    public function __construct(private LocationResolver $locations) {}

    /**
     * The user's attendance record for today, or null before their day opens.
     *
     * Looked up with whereDate() rather than an exact where() match: the
     * 'date' cast on AttendanceRecord::work_date stores a full datetime
     * string internally, so an exact-string match against toDateString()
     * would never find the row.
     */
    public function todaysRecord(User $user): ?AttendanceRecord
    {
        return AttendanceRecord::where('user_id', $user->id)
            ->whereDate('work_date', Date::today()->toDateString())
            ->first();
    }

    /**
     * The attendance card's data: today's status and times, plus today's
     * trips with the one action each allows now. Read-only.
     *
     * @return array<string, mixed>
     */
    public function todayStatus(User $user): array
    {
        $record = $this->todaysRecord($user);

        return [
            'attendance_mode' => $user->attendanceMode(),
            'status' => $record?->status ?? 'not_checked_in',
            'check_in_at' => $record?->check_in_at?->toIso8601String(),
            'check_out_at' => $record?->check_out_at?->toIso8601String(),
            'break_minutes' => $record?->break_minutes ?? 0,
            'net_minutes' => $record?->net_minutes,
            'overtime_minutes' => $record?->overtime_minutes ?? 0,
            'trips' => TodayTripRows::for($user),
        ];
    }

    /**
     * The user's latest attendance days, newest first, with their events.
     *
     * @return Collection<int, AttendanceRecord>
     */
    public function history(User $user, int $days = self::HISTORY_DAYS): Collection
    {
        return $this->historyQuery($user)->limit($days)->get();
    }

    /**
     * The user's attendance days, newest first, with their events and the
     * trip that opened each day. The caller limits or paginates it.
     *
     * @return Builder<AttendanceRecord>
     */
    public function historyQuery(User $user): Builder
    {
        return AttendanceRecord::where('user_id', $user->id)
            ->with([
                'events' => fn ($q) => $q->orderByDesc('event_time'),
                'tripPassengerEvent.trip:id,trip_number',
            ])
            ->orderByDesc('work_date');
    }

    /**
     * What the user may do with their day now, so the app shows the same
     * buttons the server allows. The day itself is opened from a trip.
     *
     * @return array{can_start_break: bool, can_end_break: bool, can_check_out: bool}
     */
    public function allowedActions(?AttendanceRecord $record): array
    {
        $status = $record?->status;

        return [
            'can_start_break' => $status === 'checked_in',
            'can_end_break' => $status === 'on_break',
            'can_check_out' => in_array($status, ['checked_in', 'on_break'], true),
        ];
    }

    /**
     * @throws AttendanceActionException
     * @throws ValidationException
     */
    public function startBreak(User $actor, array $input, array $context = []): AttendanceEvent
    {
        $this->authorize($actor);
        $record = $this->todaysRecord($actor);

        if ($previous = $this->alreadyRecorded($record, $input, 'break_start')) {
            return $previous;
        }

        $validated = Validator::make($input, self::BREAK_RULES)->validate();

        if (! $record) {
            throw new AttendanceActionException('You must be checked in before starting a break.');
        }

        $event = $record->startBreak($this->eventAttributes($actor, $validated, $context));
        $this->attachResolvedLocation($event);

        return $event;
    }

    /**
     * @throws AttendanceActionException
     * @throws ValidationException
     */
    public function endBreak(User $actor, array $input, array $context = []): AttendanceEvent
    {
        $this->authorize($actor);
        $record = $this->todaysRecord($actor);

        if ($previous = $this->alreadyRecorded($record, $input, 'break_end')) {
            return $previous;
        }

        $validated = Validator::make($input, self::BREAK_RULES)->validate();

        if (! $record) {
            throw new AttendanceActionException('You must be checked in before ending a break.');
        }

        $event = $record->endBreak($this->eventAttributes($actor, $validated, $context));
        $this->attachResolvedLocation($event);

        return $event;
    }

    /**
     * Close the user's day. It also checks them out of every trip still in
     * progress, and flags the day when the location is far from every known
     * place.
     *
     * @throws AttendanceActionException
     * @throws ValidationException
     */
    public function checkOut(User $actor, array $input, array $context = []): AttendanceEvent
    {
        $this->authorize($actor);
        $record = $this->todaysRecord($actor);

        if ($previous = $this->alreadyRecorded($record, $input, 'check_out')) {
            return $previous;
        }

        $validated = Validator::make($input, self::CHECK_OUT_RULES)->validate();

        if (! $record || ! in_array($record->status, ['checked_in', 'on_break'], true)) {
            throw new AttendanceActionException('You must be checked in before checking out.');
        }

        $tripEvent = $this->checkOutOfRunningTrips($actor, $validated);

        $event = $record->checkOut(array_merge($this->eventAttributes($actor, $validated, $context), [
            'related_trip_passenger_event_id' => $tripEvent?->id,
        ]));

        $this->attachResolvedLocation($event);
        $this->flagIfOutsideGeofence($record, $event);

        return $event;
    }

    private function authorize(User $actor): void
    {
        abort_unless($actor->can('capture-own-attendance'), 403);
    }

    /** The event a repeated idempotency_key already recorded, if any */
    private function alreadyRecorded(?AttendanceRecord $record, array $input, string $eventType): ?AttendanceEvent
    {
        $key = $input['idempotency_key'] ?? null;

        if (! $record || ! is_string($key) || $key === '') {
            return null;
        }

        return $record->events()
            ->where('idempotency_key', $key)
            ->where('event_type', $eventType)
            ->first();
    }

    /** attendance_events.source only allows self_service, biometric_device or manual */
    private function eventAttributes(User $actor, array $validated, array $context): array
    {
        return array_merge($validated, [
            'ip_address' => $context['ip_address'] ?? null,
            'source' => 'self_service',
            'actor_user_id' => $actor->id,
        ]);
    }

    /**
     * A day check-out covers every trip running right now, not just one:
     * the user is checked out of each trip they're still boarded on. A trip
     * that already recorded their check-out (e.g. by the driver) is only
     * linked. Returns the first trip event, to link to the day's event.
     */
    private function checkOutOfRunningTrips(User $user, array $gpsAttributes): ?TripPassengerEvent
    {
        $tripPassengers = TripPassenger::where('user_id', $user->id)
            ->whereIn('status', ['boarded', 'completed'])
            ->whereHas('trip', fn ($q) => $q->where('status', TripStatus::InProgress->value))
            ->orderBy('id')
            ->get();

        $firstEvent = null;

        foreach ($tripPassengers as $tripPassenger) {
            if ($tripPassenger->status === 'boarded') {
                // The day check-out records the day itself, so the trip must not close it again
                $event = $tripPassenger->markAsDropped([
                    'latitude' => $gpsAttributes['latitude'] ?? null,
                    'longitude' => $gpsAttributes['longitude'] ?? null,
                    'gps_accuracy_meters' => $gpsAttributes['gps_accuracy_meters'] ?? null,
                    'device_id' => $gpsAttributes['device_id'] ?? null,
                    'source' => 'attendance_self_service',
                    'actor_user_id' => $user->id,
                ], closeDay: false);
            } else {
                $event = $tripPassenger->passengerEvents()
                    ->where('is_valid', true)
                    ->where('event_type', 'check_out')
                    ->latest('event_time')
                    ->latest('id')
                    ->first();
            }

            $firstEvent ??= $event;
        }

        return $firstEvent;
    }

    /**
     * Fill in factory_id/location_name when neither was already captured —
     * never overrides a manually chosen checkout factory. Only the free,
     * local match runs inline; an unmatched point is resolved by Nominatim
     * on the queue instead, so this never slows down the action itself.
     */
    private function attachResolvedLocation(AttendanceEvent $event): void
    {
        if ($event->factory_id || $event->location_name) {
            return;
        }

        if ($event->latitude === null || $event->longitude === null) {
            return;
        }

        $match = $this->locations->matchKnown((float) $event->latitude, (float) $event->longitude);

        if ($match['factory_id'] || $match['location_name']) {
            $event->update([
                'location_name' => $match['location_name'],
                'factory_id' => $match['factory_id'],
            ]);
        } else {
            ResolveAttendanceEventLocation::dispatch($event->id);
        }
    }

    /**
     * A check-out far from every known factory/stop gets flagged for HR
     * review rather than blocked — GPS drift and a legitimate off-site event
     * both look identical from distance alone. Never second-guesses a
     * check-out where the user (or matchKnown()) already resolved a factory.
     */
    private function flagIfOutsideGeofence(AttendanceRecord $record, AttendanceEvent $event): void
    {
        if ($event->factory_id || $event->latitude === null || $event->longitude === null) {
            return;
        }

        $distance = $this->locations->matchKnown((float) $event->latitude, (float) $event->longitude)['distance_meters'];
        $radius = config('attendance.geofence_radius_meters', 300);

        if ($distance === null || $distance <= $radius) {
            return;
        }

        $record->update(['has_anomaly' => true]);
        $event->update([
            'metadata' => array_merge($event->metadata ?? [], [
                'geofence_flag' => true,
                'distance_meters' => $distance,
            ]),
        ]);
    }
}

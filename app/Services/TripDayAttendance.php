<?php

namespace App\Services;

use App\Enums\TripStatus;
use App\Models\AttendanceRecord;
use App\Models\Trip;
use App\Models\TripPassenger;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Attendance follows the trips: boarding a trip opens the passenger's day
 * (check-in), and getting off the last trip they're on closes it (check-out).
 * Passengers never check in to the day separately.
 */
class TripDayAttendance
{
    /**
     * Only these trips.trip_type values count as attendance (compared lowercase).
     * Every other type, including pick-up and drop-off, is boarding only.
     */
    public const ATTENDANCE_TRIP_TYPES = ['training', 'inspection', 'complaints', 'incident inspection'];

    public static function countsAttendance(Trip $trip): bool
    {
        return self::countsTripType($trip->trip_type);
    }

    public static function countsTripType(?string $tripType): bool
    {
        return in_array(strtolower((string) $tripType), self::ATTENDANCE_TRIP_TYPES, true);
    }

    public static function boarded(TripPassenger $passenger, CarbonInterface|string|null $at, ?int $actorId = null, ?int $eventId = null): void
    {
        $passenger->loadMissing('trip');

        if (! $passenger->trip || ! self::countsAttendance($passenger->trip)) {
            return;
        }

        $eventTime = self::time($at);

        $record = AttendanceRecord::where('user_id', $passenger->user_id)
            ->whereDate('work_date', $eventTime->toDateString())
            ->first()
            ?? AttendanceRecord::create([
                'user_id' => $passenger->user_id,
                'work_date' => $eventTime->toDateString(),
                'status' => 'checked_out',
            ]);

        if (in_array($record->status, ['checked_in', 'on_break'], true)) {
            return;
        }

        $record->checkIn([
            'event_time' => $eventTime,
            'source' => self::source($passenger, $actorId),
            'actor_user_id' => $actorId,
            'related_trip_passenger_event_id' => $eventId,
        ]);

        // Attendance that came from a trip: link the trip and mark the day as trip-based
        $record->update([
            'used_transport' => true,
            'trip_passenger_event_id' => $eventId,
        ]);
    }

    public static function dropped(TripPassenger $passenger, CarbonInterface|string|null $at, ?int $actorId = null): void
    {
        $passenger->loadMissing('trip');

        if (! $passenger->trip || ! self::countsAttendance($passenger->trip)) {
            return;
        }

        $eventTime = self::time($at);

        // Still on another attendance trip today? Then the day stays open.
        $stillOnTrip = TripPassenger::where('user_id', $passenger->user_id)
            ->where('status', 'boarded')
            ->whereHas('trip', fn ($q) => $q
                ->where('status', TripStatus::InProgress->value)
                ->whereIn(DB::raw('LOWER(trip_type)'), self::ATTENDANCE_TRIP_TYPES))
            ->exists();

        if ($stillOnTrip) {
            return;
        }

        $record = AttendanceRecord::where('user_id', $passenger->user_id)
            ->whereDate('work_date', $eventTime->toDateString())
            ->first();

        if (! $record || ! in_array($record->status, ['checked_in', 'on_break'], true)) {
            return;
        }

        $record->checkOut([
            'event_time' => $eventTime,
            'source' => self::source($passenger, $actorId),
            'actor_user_id' => $actorId,
        ]);
    }

    /** attendance_events.source only allows self_service, biometric_device or manual */
    private static function source(TripPassenger $passenger, ?int $actorId): string
    {
        return $actorId === null || (int) $actorId === (int) $passenger->user_id ? 'self_service' : 'manual';
    }

    private static function time(CarbonInterface|string|null $at): Carbon
    {
        if ($at instanceof CarbonInterface) {
            return Carbon::instance($at);
        }

        return $at ? Carbon::parse($at) : now();
    }
}

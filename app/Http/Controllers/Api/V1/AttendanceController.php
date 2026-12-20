<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\AttendanceDayResource;
use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use App\Services\AttendanceService;
use App\Services\TodayTripRows;
use App\Services\TripDayAttendance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The user's own attendance day from the mobile app: today, breaks, the day
 * check-out and the history. The rules are in AttendanceService, shared with
 * the web.
 *
 * There is no check-in here: the day opens when the user checks in on a
 * counted trip (POST /trips/{trip}/passengers/{tripPassenger}/check-in).
 *
 * Send an idempotency_key (a UUID made when the button is tapped) with every
 * action: a retry with the same key returns the first result instead of an
 * error, so the app can safely resend after a lost connection.
 */
class AttendanceController extends Controller
{
    public function __construct(private AttendanceService $attendance) {}

    /**
     * Today's day (null before it opens), the buttons allowed now, and
     * today's trips with the one action each allows.
     */
    public function today(Request $request): JsonResponse
    {
        $user = $request->user();
        $record = $this->attendance->todaysRecord($user);
        $record?->load([
            'events' => fn ($q) => $q->orderBy('event_time'),
            'tripPassengerEvent.trip:id,trip_number',
        ]);

        $trips = array_map(fn (array $row) => array_merge($row, [
            'counts_attendance' => TripDayAttendance::countsTripType($row['trip_type']),
        ]), TodayTripRows::for($user));

        return response()->json([
            'data' => [
                'date' => today()->toDateString(),
                'attendance_mode' => $user->attendanceMode(),
                'status' => $record?->status ?? 'not_checked_in',
                'day' => $record ? AttendanceDayResource::make($record) : null,
                'actions' => $this->attendance->allowedActions($record),
                'trips' => $trips,
            ],
        ]);
    }

    public function breakStart(Request $request): AttendanceDayResource
    {
        $event = $this->attendance->startBreak($request->user(), $request->all(), $this->context($request));

        return $this->result($event);
    }

    public function breakEnd(Request $request): AttendanceDayResource
    {
        $event = $this->attendance->endBreak($request->user(), $request->all(), $this->context($request));

        return $this->result($event);
    }

    /**
     * Close the day. The user is also checked out of every trip still
     * running.
     */
    public function checkOut(Request $request): AttendanceDayResource
    {
        $event = $this->attendance->checkOut($request->user(), $request->all(), $this->context($request));

        return $this->result($event);
    }

    /** Earlier days, newest first; optionally from/to a date */
    public function history(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'from' => 'nullable|date',
            'to' => 'nullable|date|after_or_equal:from',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);

        $days = $this->attendance->historyQuery($request->user())
            ->when($validated['from'] ?? null, fn ($q, $from) => $q->whereDate('work_date', '>=', $from))
            ->when($validated['to'] ?? null, fn ($q, $to) => $q->whereDate('work_date', '<=', $to))
            ->paginate($validated['per_page'] ?? 30)
            ->withQueryString();

        return AttendanceDayResource::collection($days);
    }

    /**
     * The day as it is now, plus the event that was recorded (or the earlier
     * one, on a retry) and the buttons allowed now.
     */
    private function result(AttendanceEvent $event): AttendanceDayResource
    {
        $record = AttendanceRecord::with([
            'events' => fn ($q) => $q->orderBy('event_time'),
            'tripPassengerEvent.trip:id,trip_number',
        ])->findOrFail($event->attendance_record_id);

        return AttendanceDayResource::make($record)->additional([
            'event' => AttendanceDayResource::event($event),
            'actions' => $this->attendance->allowedActions($record),
        ]);
    }

    /** @return array{ip_address: ?string} */
    private function context(Request $request): array
    {
        return ['ip_address' => $request->ip()];
    }
}

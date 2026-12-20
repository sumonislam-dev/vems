<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\TripPassengerResource;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\TripPassengerEvent;
use App\Services\PassengerAttendanceService;
use Illuminate\Http\Request;

/**
 * Passenger check-in, check-out and no-show from the mobile app. The rules
 * (who may, when, GPS required) are in PassengerAttendanceService, shared
 * with the web. Events are recorded with source "mobile".
 *
 * Send an idempotency_key (a UUID made when the button is tapped) with every
 * action: a retry with the same key returns the first result instead of an
 * error, so the app can safely resend after a lost connection.
 */
class TripPassengerController extends Controller
{
    public function __construct(private PassengerAttendanceService $attendance) {}

    public function checkIn(Request $request, Trip $trip, TripPassenger $tripPassenger): TripPassengerResource
    {
        $event = $this->attendance->checkIn($trip, $tripPassenger, $request->user(), $request->all(), $this->context($request));

        return $this->result($tripPassenger, $event);
    }

    public function checkOut(Request $request, Trip $trip, TripPassenger $tripPassenger): TripPassengerResource
    {
        $event = $this->attendance->checkOut($trip, $tripPassenger, $request->user(), $request->all(), $this->context($request));

        return $this->result($tripPassenger, $event);
    }

    public function noShow(Request $request, Trip $trip, TripPassenger $tripPassenger): TripPassengerResource
    {
        $event = $this->attendance->markNoShow($trip, $tripPassenger, $request->user(), $request->all(), $this->context($request));

        return $this->result($tripPassenger, $event);
    }

    /**
     * The passenger as they are now, plus the event that was recorded (or
     * the earlier one, on a retry).
     */
    private function result(TripPassenger $passenger, TripPassengerEvent $event): TripPassengerResource
    {
        $passenger->refresh()->load([
            'user' => fn ($q) => $q->withoutGlobalScopes(),
            'pickupStop' => fn ($q) => $q->withoutGlobalScopes(),
            'dropoffStop' => fn ($q) => $q->withoutGlobalScopes(),
        ]);

        return TripPassengerResource::make($passenger)->additional([
            'event' => [
                'id' => $event->id,
                'event_type' => $event->event_type,
                'event_time' => $event->event_time?->toIso8601String(),
                'idempotency_key' => $event->idempotency_key,
            ],
        ]);
    }

    /**
     * @return array{source: string, ip_address: ?string, user_agent: ?string}
     */
    private function context(Request $request): array
    {
        return [
            'source' => 'mobile',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];
    }
}

<?php

namespace App\Http\Controllers;

use App\Exceptions\TripActionException;
use App\Models\Trip;
use App\Models\TripPassenger;
use App\Models\TripPassengerEvent;
use App\Services\PassengerAttendanceService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Web endpoints for passenger check-in, check-out, no-show and corrections.
 * The rules live in PassengerAttendanceService (shared with the mobile API);
 * this controller only turns the result into a redirect with a flash message.
 */
class TripPassengerController extends Controller implements HasMiddleware
{
    public function __construct(private PassengerAttendanceService $attendance) {}

    public static function middleware(): array
    {
        return [
            // Passengers may check themselves in/out (checked per passenger in
            // PassengerAttendanceService); no-show stays staff-only
            new Middleware('permission:capture-passenger-attendance|capture-own-trip-attendance', only: ['checkIn', 'checkOut']),
            new Middleware('permission:capture-passenger-attendance', only: ['markNoShow']),
            new Middleware('permission:correct-passenger-attendance', only: ['correctEvent']),
        ];
    }

    public function checkIn(Request $request, Trip $trip, TripPassenger $tripPassenger): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->attendance->checkIn($trip, $tripPassenger, $request->user(), $request->all(), $this->context($request)),
            'Passenger checked in successfully.',
        );
    }

    public function checkOut(Request $request, Trip $trip, TripPassenger $tripPassenger): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->attendance->checkOut($trip, $tripPassenger, $request->user(), $request->all(), $this->context($request)),
            'Passenger checked out successfully.',
        );
    }

    public function markNoShow(Request $request, Trip $trip, TripPassenger $tripPassenger): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->attendance->markNoShow($trip, $tripPassenger, $request->user(), $request->all(), $this->context($request)),
            'Passenger marked as no-show.',
        );
    }

    public function correctEvent(Request $request, Trip $trip, TripPassenger $tripPassenger, TripPassengerEvent $tripPassengerEvent): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->attendance->correctEvent($trip, $tripPassenger, $tripPassengerEvent, $request->user(), $request->all(), $this->context($request)),
            'Passenger event corrected successfully.',
        );
    }

    /**
     * Where the request came from, stored on the passenger event.
     *
     * @return array{source: string, ip_address: ?string, user_agent: ?string}
     */
    private function context(Request $request): array
    {
        return [
            'source' => 'web',
            'ip_address' => $request->ip(),
            'user_agent' => $request->userAgent(),
        ];
    }

    /**
     * Run one attendance action: a refused action shows the rule's message,
     * anything else (403, 404, validation) goes to Laravel as usual.
     */
    private function attempt(callable $action, string $success): RedirectResponse
    {
        try {
            $action();
        } catch (TripActionException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }
}

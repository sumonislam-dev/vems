<?php

namespace App\Http\Resources\Api\V1;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Models\User;
use App\Services\PassengerAttendanceService;
use App\Services\TripStateService;
use App\Services\VehicleTracking\TripVehicleLocationService;
use Illuminate\Http\Request;

/**
 * One trip for the trip screen: the list fields, the passengers, and
 * `actions`: which buttons this user may press right now. The flags come
 * from the same checks the services use when the button is pressed, so
 * the app never shows a button the server would refuse for permissions.
 *
 * @mixin Trip
 */
class TripDetailResource extends TripResource
{
    public function toArray(Request $request): array
    {
        return [
            ...parent::toArray($request),
            'description' => $this->description,
            'odometer_start' => $this->odometer_start,
            'odometer_end' => $this->odometer_end,
            // Why it was rejected, for the requester; null otherwise
            'rejection_reason' => $this->status === TripStatus::Rejected->value ? $this->rejection_reason : null,
            'passengers' => TripPassengerResource::collection($this->whenLoaded('passengers')),
            'actions' => $this->actionsFor($request->user()),
        ];
    }

    /**
     * @return array{can_approve: bool, can_reject: bool, can_start: bool, can_complete: bool, can_record_passengers: bool, my_passenger_id: ?int, can_check_in_self: bool, can_track_vehicle: bool}
     */
    private function actionsFor(User $user): array
    {
        $states = app(TripStateService::class);
        $attendance = app(PassengerAttendanceService::class);
        $inProgress = $this->status === TripStatus::InProgress->value;
        $managesPassengers = $attendance->mayManage($user, $this->resource);
        $myPassenger = $this->relationLoaded('passengers')
            ? $this->passengers->firstWhere('user_id', $user->id)
            : null;

        $pending = $this->status === TripStatus::Pending->value;

        return [
            'can_approve' => $pending && $user->canApproveTrip($this->resource),
            'can_reject' => $pending && $user->canRejectTrip($this->resource),
            'can_start' => $this->canTransitionTo(TripStatus::InProgress)
                && $this->vehicle_id !== null
                && $states->mayStartOrComplete($this->resource, $user),
            'can_complete' => $this->canTransitionTo(TripStatus::Completed)
                && $states->mayStartOrComplete($this->resource, $user, complete: true),
            // Check in, check out and no-show for every passenger (driver or staff)
            'can_record_passengers' => $inProgress && $managesPassengers,
            // The user's own passenger row, for "Check me in / out"
            'my_passenger_id' => $myPassenger?->id,
            'can_check_in_self' => $inProgress
                && $myPassenger !== null
                && ! $managesPassengers
                && $user->can('capture-own-trip-attendance'),
            // The vehicle on the map: people on the trip, once it has started
            'can_track_vehicle' => app(TripVehicleLocationService::class)->mayTrack($this->resource, $user),
        ];
    }
}

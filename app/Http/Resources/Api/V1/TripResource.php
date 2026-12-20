<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Trip;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A trip in a list (the app's trip cards). TripDetailResource adds the
 * passengers and what the user may do with the trip.
 *
 * Dates are Y-m-d and times H:i in the app's time zone (Asia/Dhaka);
 * timestamps are ISO 8601 with the offset.
 *
 * @mixin Trip
 */
class TripResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $vehicle = $this->relationLoaded('vehicle') ? $this->vehicle : null;
        $driver = $vehicle?->relationLoaded('driver') ? $vehicle->driver : null;

        return [
            'id' => $this->id,
            'trip_number' => $this->trip_number,
            'status' => $this->status,
            'trip_type' => $this->trip_type,
            'schedule_type' => $this->schedule_type,
            'scheduled_date' => $this->scheduled_date?->format('Y-m-d'),
            'scheduled_start_time' => self::time($this->scheduled_start_time),
            'scheduled_end_time' => self::time($this->scheduled_end_time),
            'start_location' => $this->start_location,
            'end_location' => $this->end_location,
            'actual_start_time' => $this->actual_start_time?->toIso8601String(),
            'actual_end_time' => $this->actual_end_time?->toIso8601String(),
            'vehicle' => $vehicle ? [
                'id' => $vehicle->id,
                'registration_number' => $vehicle->registration_number,
                'name' => trim($vehicle->brand.' '.$vehicle->model),
            ] : null,
            // Name only: whether passengers see the driver's phone is still
            // an open question (MOBILE_APP_PLAN.md §14.2)
            'driver' => $driver ? ['id' => $driver->id, 'name' => $driver->name] : null,
            'route' => $this->whenLoaded('vehicleRoute', fn () => $this->vehicleRoute
                ? ['id' => $this->vehicleRoute->id, 'name' => $this->vehicleRoute->name]
                : null),
            'requester' => $this->whenLoaded('requester', fn () => $this->requester
                ? ['id' => $this->requester->id, 'name' => $this->requester->name]
                : null),
            'department' => $this->whenLoaded('department', fn () => $this->department
                ? ['id' => $this->department->id, 'name' => $this->department->name]
                : null),
            'passenger_count' => $this->whenCounted('passengers'),
        ];
    }

    /** "08:30:00" → "08:30" */
    private static function time(?string $value): ?string
    {
        return $value === null ? null : substr($value, 0, 5);
    }
}

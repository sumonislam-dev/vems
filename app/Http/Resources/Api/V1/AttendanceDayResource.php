<?php

namespace App\Http\Resources\Api\V1;

use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One attendance day: its status (checked_in, on_break, checked_out), times,
 * worked minutes, the trip that opened it, and its events. A corrected event
 * stays in the list with is_valid false.
 *
 * @mixin AttendanceRecord
 */
class AttendanceDayResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'work_date' => $this->work_date->toDateString(),
            'status' => $this->status,
            'check_in_at' => $this->check_in_at?->toIso8601String(),
            'check_out_at' => $this->check_out_at?->toIso8601String(),
            'break_minutes' => (int) $this->break_minutes,
            'gross_minutes' => $this->gross_minutes,
            'net_minutes' => $this->net_minutes,
            'overtime_minutes' => (int) $this->overtime_minutes,
            'used_transport' => (bool) $this->used_transport,
            'has_anomaly' => (bool) $this->has_anomaly,
            'trip' => $this->whenLoaded('tripPassengerEvent', fn () => $this->tripPassengerEvent?->trip ? [
                'id' => $this->tripPassengerEvent->trip->id,
                'trip_number' => $this->tripPassengerEvent->trip->trip_number,
            ] : null),
            'events' => $this->whenLoaded('events', fn () => $this->events->map(fn (AttendanceEvent $event) => self::event($event))->values()),
        ];
    }

    /** @return array<string, mixed> */
    public static function event(AttendanceEvent $event): array
    {
        return [
            'id' => $event->id,
            'event_type' => $event->event_type,
            'event_time' => $event->event_time?->toIso8601String(),
            'location_name' => $event->location_name,
            'is_valid' => (bool) $event->is_valid,
            'idempotency_key' => $event->idempotency_key,
        ];
    }
}

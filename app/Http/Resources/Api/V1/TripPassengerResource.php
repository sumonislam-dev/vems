<?php

namespace App\Http\Resources\Api\V1;

use App\Models\Stop;
use App\Models\TripPassenger;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One passenger on a trip: who, where they get on and off, and their
 * status (pending, boarded, completed, no_show). Only name and employee ID,
 * no phone numbers or other personal details.
 *
 * @mixin TripPassenger
 */
class TripPassengerResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'user' => $this->whenLoaded('user', fn () => $this->user ? [
                'id' => $this->user->id,
                'name' => $this->user->name,
                'employee_id' => $this->user->employee_id,
            ] : null),
            'pickup_stop' => $this->whenLoaded('pickupStop', fn () => self::stop($this->pickupStop)),
            'dropoff_stop' => $this->whenLoaded('dropoffStop', fn () => self::stop($this->dropoffStop)),
            'boarded_at' => $this->boarded_at?->toIso8601String(),
            'dropped_at' => $this->dropped_at?->toIso8601String(),
        ];
    }

    private static function stop(?Stop $stop): ?array
    {
        return $stop ? [
            'id' => $stop->id,
            'name' => $stop->name,
            'latitude' => $stop->latitude,
            'longitude' => $stop->longitude,
        ] : null;
    }
}

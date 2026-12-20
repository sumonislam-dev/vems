<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Arr;

/**
 * One in-app notification (the web's bell): its message, and in data the
 * ids the app needs to open the right screen (trip_id, complaint_id, ...)
 * in payload. A push carries the same values in its data.
 *
 * @mixin DatabaseNotification
 */
class NotificationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $data = $this->data ?? [];

        return [
            'id' => $this->id,
            'type' => $data['type'] ?? null,
            'message' => $data['message'] ?? null,
            // Not called data: a single resource with a data key is not wrapped in data
            'payload' => (object) Arr::except($data, ['type', 'message']),
            'read_at' => $this->read_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}

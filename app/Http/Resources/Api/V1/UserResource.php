<?php

namespace App\Http\Resources\Api\V1;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * The logged-in user as the mobile app sees it. Only what the app's screens
 * need: no documents, IDs, addresses or login history.
 *
 * @mixin User
 */
class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'username' => $this->username,
            'email' => $this->email,
            'employee_id' => $this->employee_id,
            'designation' => $this->designation,
            'user_type' => $this->user_type,
            'official_phone' => $this->official_phone,
            'department' => $this->department ? [
                'id' => $this->department->id,
                'name' => $this->department->name,
            ] : null,
            // Drivers only: available, on_trip, ...
            'driver_status' => $this->user_type === 'driver' ? $this->driver_status : null,
            // self_service or biometric (see MOBILE_APP_PLAN.md §6.4)
            'attendance_mode' => $this->attendanceMode(),
        ];
    }
}

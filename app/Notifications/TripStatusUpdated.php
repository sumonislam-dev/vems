<?php

namespace App\Notifications;

use App\Enums\TripStatus;
use App\Models\Trip;
use App\Notifications\Channels\ExpoPushChannel;
use App\Notifications\Concerns\PushesToDevices;
use Illuminate\Notifications\Notification;

/** Shown in the bell and pushed to the user's phones */
class TripStatusUpdated extends Notification
{
    use PushesToDevices;

    public function __construct(protected Trip $trip, protected string $status) {}

    /**
     * @return array<int, string>
     */
    public function via(mixed $notifiable): array
    {
        return ['database', ExpoPushChannel::class];
    }

    public function toDatabase(mixed $notifiable): array
    {
        return [
            'type' => 'trip_status_updated',
            'trip_id' => $this->trip->id,
            'trip_number' => $this->trip->trip_number,
            'status' => $this->status,
            'message' => $this->status === TripStatus::Approved->value
                ? "Your trip {$this->trip->trip_number} was approved."
                : "Your trip {$this->trip->trip_number} was rejected.",
            'url' => route('trips.show', $this->trip->id),
        ];
    }
}

<?php

namespace App\Notifications;

use App\Models\TripFeedback;
use App\Notifications\Channels\ExpoPushChannel;
use App\Notifications\Concerns\PushesToDevices;
use Illuminate\Notifications\Notification;

/** Shown in the bell and pushed to the user's phones */
class ComplaintAssigned extends Notification
{
    use PushesToDevices;

    public function __construct(protected TripFeedback $complaint) {}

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
            'type' => 'complaint_assigned',
            'complaint_id' => $this->complaint->id,
            'subject' => $this->complaint->subject,
            'message' => "You were assigned: {$this->complaint->subject}",
            'url' => route('complaints.show', $this->complaint->id),
        ];
    }
}

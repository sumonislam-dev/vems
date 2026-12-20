<?php

namespace App\Notifications;

use App\Notifications\Channels\ExpoPushChannel;
use App\Notifications\Concerns\PushesToDevices;
use Illuminate\Notifications\Notification;

/**
 * A plain in-app (bell) notification: a message and an optional link,
 * also pushed to the user's phones. Used by TripNotifier and the scheduled
 * reminder commands. $context adds ids for the mobile app to open the right
 * screen (trip_id, complaint_id).
 */
class AlertNotification extends Notification
{
    use PushesToDevices;

    /**
     * @param  array<string, int|string>  $context
     */
    public function __construct(
        protected string $type,
        protected string $message,
        protected ?string $url = null,
        protected array $context = [],
    ) {}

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
            'type' => $this->type,
            'message' => $this->message,
            'url' => $this->url,
            ...$this->context,
        ];
    }
}

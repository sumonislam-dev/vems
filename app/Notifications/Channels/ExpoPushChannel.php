<?php

namespace App\Notifications\Channels;

use App\Jobs\SendExpoPushNotifications;
use App\Models\User;
use Illuminate\Notifications\Notification;

/**
 * Sends a notification as a push to every phone where the user is logged in
 * to the mobile app (device_tokens). The notification gives the message with
 * toPush(); the push itself goes out from the queue, so the web request that
 * caused it never waits for Expo.
 *
 * Nothing is sent when PUSH_ENABLED is false or the user has no phone.
 */
class ExpoPushChannel
{
    /** Expo accepts at most 100 messages per request */
    public const BATCH_SIZE = 100;

    public function send(object $notifiable, Notification $notification): void
    {
        if (! config('services.expo.enabled') || ! $notifiable instanceof User || ! method_exists($notification, 'toPush')) {
            return;
        }

        $tokens = $notifiable->deviceTokens()->pluck('token');
        if ($tokens->isEmpty()) {
            return;
        }

        $push = $notification->toPush($notifiable);
        if (! $push) {
            return;
        }

        $tokens
            ->map(fn (string $token) => [
                'to' => $token,
                'title' => $push['title'],
                'body' => $push['body'],
                'data' => (object) ($push['data'] ?? []),
                'sound' => 'default',
                'priority' => 'high',
            ])
            ->chunk(self::BATCH_SIZE)
            // After the commit: an event rolled back must not reach a phone
            ->each(fn ($messages) => SendExpoPushNotifications::dispatch($messages->values()->all())->afterCommit());
    }
}

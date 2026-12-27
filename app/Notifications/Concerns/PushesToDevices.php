<?php

namespace App\Notifications\Concerns;

use Illuminate\Support\Arr;

/**
 * For a notification that is also pushed to the mobile app: the push shows
 * the same message as the bell (toDatabase()['message']), and its data
 * carries the rest (type, trip_id, complaint_id, ...) so the app can open
 * the right screen, plus notification_id: Laravel gives the bell's copy the
 * same id, so a tapped push can mark it read.
 */
trait PushesToDevices
{
    /**
     * @return array{title: string, body: string, data: array<string, mixed>}|null
     */
    public function toPush(object $notifiable): ?array
    {
        $data = $this->toDatabase($notifiable);

        if (empty($data['message'])) {
            return null;
        }

        return [
            'title' => (string) config('app.name'),
            'body' => (string) $data['message'],
            'data' => [...Arr::except($data, ['message']), 'notification_id' => $this->id],
        ];
    }
}

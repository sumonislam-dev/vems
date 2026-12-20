<?php

namespace App\Jobs;

use App\Models\DeviceToken;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Jobs\SyncJob;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Sends one batch (at most 100) of push messages to Expo
 * (https://docs.expo.dev/push-notifications/sending-notifications/).
 *
 * Expo answers with one ticket per message, in order. A phone that no
 * longer has the app ("DeviceNotRegistered") has its token deleted. A
 * server error or timeout is retried (logged and dropped when the queue is
 * sync); any other refusal is logged and dropped, since sending it again
 * would fail the same way.
 */
class SendExpoPushNotifications implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    /**
     * @param  list<array<string, mixed>>  $messages
     */
    public function __construct(public array $messages) {}

    public function handle(): void
    {
        if (! config('services.expo.enabled') || $this->messages === []) {
            return;
        }

        $request = Http::acceptJson()
            ->asJson()
            ->timeout(config('services.expo.timeout', 10));

        if ($accessToken = config('services.expo.access_token')) {
            $request = $request->withToken($accessToken);
        }

        try {
            $response = $request->post(config('services.expo.push_url'), $this->messages);
            if ($response->serverError()) {
                $response->throw();
            }
        } catch (Throwable $e) {
            // On a real queue, retry later. Run inline (QUEUE_CONNECTION=sync),
            // an Expo outage must not fail the action that sent the push.
            if ($this->job && ! $this->job instanceof SyncJob) {
                throw $e;
            }

            Log::warning('Expo push failed.', ['error' => $e->getMessage()]);

            return;
        }

        if ($response->failed()) {
            Log::warning('Expo refused a push batch.', [
                'status' => $response->status(),
                'errors' => $response->json('errors'),
            ]);

            return;
        }

        $this->handleTickets($response->json('data') ?? []);
    }

    /**
     * @param  list<array<string, mixed>>  $tickets
     */
    private function handleTickets(array $tickets): void
    {
        $unregistered = [];

        foreach ($tickets as $index => $ticket) {
            if (($ticket['status'] ?? null) !== 'error') {
                continue;
            }

            $token = (string) ($this->messages[$index]['to'] ?? '');
            $error = $ticket['details']['error'] ?? null;

            if ($error === 'DeviceNotRegistered') {
                $unregistered[] = $token;

                continue;
            }

            Log::warning('Expo could not deliver a push.', [
                'token' => DeviceToken::mask($token),
                'error' => $error,
                'message' => $ticket['message'] ?? null,
            ]);
        }

        if ($unregistered !== []) {
            DeviceToken::whereIn('token', $unregistered)->delete();
        }
    }
}

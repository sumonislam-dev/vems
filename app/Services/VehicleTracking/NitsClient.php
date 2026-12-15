<?php

namespace App\Services\VehicleTracking;

use Carbon\CarbonInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * Reads raw position records from the NITS vendor API for one tracker and a
 * time window on one date (docs/MOBILE_APP_PLAN.md §4A.13). The API answers
 * HTTP 200 with a JSON object inside an HTML <pre> block.
 */
class NitsClient
{
    /**
     * @return list<array<string, mixed>> raw records, untouched
     *
     * @throws TrackerUnavailableException
     */
    public function fetchWindow(
        string $deviceNumber,
        CarbonInterface $from,
        CarbonInterface $to,
        ?string $account = null,
        ?string $url = null,
    ): array {
        $tz = config('services.nits.timezone');

        try {
            $response = Http::timeout((int) config('services.nits.timeout'))
                ->get($url ?: config('services.nits.base_url'), [
                    'user_name' => $account ?: config('services.nits.user_name'),
                    'device_number' => $deviceNumber,
                    'date' => $from->copy()->setTimezone($tz)->toDateString(),
                    's_time' => $from->copy()->setTimezone($tz)->format('H:i:s'),
                    'e_time' => $to->copy()->setTimezone($tz)->format('H:i:s'),
                ]);
        } catch (ConnectionException) {
            throw new TrackerUnavailableException('Vendor API did not respond.');
        }

        if (! $response->successful()) {
            throw new TrackerUnavailableException('Vendor API returned HTTP '.$response->status().'.');
        }

        return $this->parse($response->body());
    }

    /**
     * @return list<array<string, mixed>>
     *
     * @throws TrackerUnavailableException
     */
    public function parse(string $body): array
    {
        if (preg_match('/<pre[^>]*>(.*?)<\/pre>/is', $body, $matches)) {
            $body = $matches[1];
        }

        $json = json_decode(trim(html_entity_decode($body, ENT_QUOTES | ENT_HTML5)), true);

        if (! is_array($json)) {
            throw new TrackerUnavailableException('Vendor API response is not JSON.');
        }

        // The vendor answers "success": 0 ("Wrong Information") when the account
        // does not hold this device. That is a configuration error, not "no data".
        if (array_key_exists('success', $json) && in_array($json['success'], [0, false, '0'], true)) {
            throw new TrackerUnavailableException('Vendor rejected this account or device.');
        }

        $key = config('services.nits.records_key');

        if ($key === null) {
            return array_is_list($json) ? array_values(array_filter($json, 'is_array')) : [];
        }

        $records = data_get($json, $key);

        return is_array($records) ? array_values(array_filter($records, 'is_array')) : [];
    }
}

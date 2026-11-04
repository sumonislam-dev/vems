<?php

namespace App\Console\Commands;

use App\Models\Vehicle;
use App\Services\VehicleTracking\NitsClient;
use App\Services\VehicleTracking\NitsPointMapper;
use App\Services\VehicleTracking\TrackerUnavailableException;
use App\Services\VehicleTracking\VehicleLocationRecorder;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Every minute: asks the NITS vendor API for the last few minutes of positions
 * for each vehicle with a tracker, and stores them. Does nothing when the
 * vendor account is not configured (see services.nits).
 */
class PollVehicleLocations extends Command
{
    protected $signature = 'vems:poll-vehicle-locations {--minutes=15 : Length of the window to fetch, in minutes}';

    protected $description = 'Fetch recent GPS positions from the vendor tracker API';

    public function handle(NitsClient $client, NitsPointMapper $mapper, VehicleLocationRecorder $recorder): int
    {
        if (blank(config('services.nits.user_name'))) {
            $this->info('NITS vendor account is not configured; skipping.');

            return self::SUCCESS;
        }

        if (! $mapper->isConfigured()) {
            $this->warn('NITS field mapping is not configured (services.nits.fields); no positions stored.');

            return self::SUCCESS;
        }

        $tz = config('services.nits.timezone');
        $to = now()->setTimezone($tz);
        $from = $to->copy()->subMinutes(max(1, (int) $this->option('minutes')));

        $vehicles = Vehicle::withoutGlobalScopes()->whereNotNull('tracker_device_number')->get();
        $totals = ['accepted' => 0, 'duplicate' => 0, 'rejected' => 0, 'unmapped' => 0, 'failed' => 0];

        foreach ($vehicles as $vehicle) {
            try {
                $raw = $client->fetchWindow($vehicle->tracker_device_number, $from, $to);
            } catch (TrackerUnavailableException $e) {
                $totals['failed']++;
                Log::warning('Vehicle tracker poll failed', [
                    'vehicle_id' => $vehicle->id,
                    'device' => $this->maskDevice($vehicle->tracker_device_number),
                    'reason' => $e->getMessage(),
                ]);

                continue;
            }

            $points = [];
            foreach ($raw as $record) {
                $point = $mapper->map($record);
                if ($point === null) {
                    $totals['unmapped']++;
                } else {
                    $points[] = $point;
                }
            }

            $result = $recorder->record($vehicle, $points, 'vendor_api', $vehicle->tracker_device_number);
            foreach ($result as $key => $count) {
                $totals[$key] += $count;
            }
        }

        $this->info(sprintf(
            'Vehicles polled: %d. Accepted: %d, duplicate: %d, rejected: %d, unmapped: %d, failed: %d.',
            $vehicles->count(),
            $totals['accepted'],
            $totals['duplicate'],
            $totals['rejected'],
            $totals['unmapped'],
            $totals['failed'],
        ));

        return self::SUCCESS;
    }

    /**
     * Logs only the last digits of a device number.
     */
    private function maskDevice(string $device): string
    {
        return str_repeat('*', max(0, strlen($device) - 4)).substr($device, -4);
    }
}

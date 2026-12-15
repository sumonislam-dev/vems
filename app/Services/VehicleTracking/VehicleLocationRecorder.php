<?php

namespace App\Services\VehicleTracking;

use App\Enums\TripStatus;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Stores normalised positions for one vehicle, following the ingest rules in
 * docs/MOBILE_APP_PLAN.md §4A.5: a duplicate is ignored, a point too far in
 * the future or moving impossibly fast is rejected, and the vehicle's
 * "current position" only moves forward in time.
 */
class VehicleLocationRecorder
{
    /** Maximum plausible speed between two points, km/h */
    public const MAX_SPEED_KMH = 150;

    /** Points more than this far ahead of server time are rejected */
    public const MAX_FUTURE_SECONDS = 120;

    /**
     * @param  list<array{recorded_at: Carbon, latitude: float, longitude: float, speed_kmh: ?float, heading_degrees: ?int}>  $points
     * @return array{accepted: int, duplicate: int, rejected: int}
     */
    public function record(Vehicle $vehicle, array $points, string $source = 'vendor_api', ?string $deviceId = null): array
    {
        $result = ['accepted' => 0, 'duplicate' => 0, 'rejected' => 0];
        $newest = null;
        $now = now();

        usort($points, fn ($a, $b) => $a['recorded_at']->timestamp <=> $b['recorded_at']->timestamp);

        foreach ($points as $point) {
            if ($point['recorded_at']->gt($now->copy()->addSeconds(self::MAX_FUTURE_SECONDS))) {
                $result['rejected']++;

                continue;
            }

            $previous = $this->previousPoint($vehicle, $point['recorded_at']);

            if ($previous && $this->impliedSpeedKmh($previous, $point) > self::MAX_SPEED_KMH) {
                $result['rejected']++;

                continue;
            }

            $inserted = DB::table('vehicle_locations')->insertOrIgnore([
                'vehicle_id' => $vehicle->id,
                'trip_id' => $this->tripAt($vehicle, $point['recorded_at']),
                'recorded_at' => $point['recorded_at'],
                'received_at' => $now,
                'latitude' => $point['latitude'],
                'longitude' => $point['longitude'],
                'speed_kmh' => $point['speed_kmh'],
                'heading_degrees' => $point['heading_degrees'],
                'source' => $source,
                'device_id' => $deviceId,
                'idempotency_key' => $this->idempotencyKey($deviceId, $point['recorded_at']),
            ]);

            if ($inserted === 0) {
                $result['duplicate']++;

                continue;
            }

            $result['accepted']++;
            $newest = $newest === null || $point['recorded_at']->gt($newest['recorded_at']) ? $point : $newest;
        }

        if ($newest !== null) {
            $this->advanceSnapshot($vehicle, $newest);
        }

        return $result;
    }

    /**
     * The trip the vehicle was running at $at: started (driver's Start, which
     * sets actual_start_time) and not yet completed at that moment. Null when
     * the vehicle wasn't on a trip, so its position is still stored.
     */
    private function tripAt(Vehicle $vehicle, Carbon $at): ?int
    {
        return DB::table('trips')
            ->where('vehicle_id', $vehicle->id)
            ->whereIn('status', [TripStatus::InProgress->value, TripStatus::Completed->value])
            ->where('actual_start_time', '<=', $at)
            ->where(fn ($q) => $q->whereNull('actual_end_time')->orWhere('actual_end_time', '>=', $at))
            ->orderByDesc('actual_start_time')
            ->value('id');
    }

    /**
     * Vendor records carry no id, so the device number plus the vendor's
     * timestamp identifies a point.
     */
    private function idempotencyKey(?string $deviceId, Carbon $recordedAt): string
    {
        return ($deviceId ?? 'none').'|'.$recordedAt->copy()->utc()->format('Y-m-d H:i:s');
    }

    /**
     * @return array{recorded_at: Carbon, latitude: float, longitude: float}|null
     */
    private function previousPoint(Vehicle $vehicle, Carbon $before): ?array
    {
        $row = DB::table('vehicle_locations')
            ->where('vehicle_id', $vehicle->id)
            ->where('recorded_at', '<', $before)
            ->orderByDesc('recorded_at')
            ->first(['recorded_at', 'latitude', 'longitude']);

        return $row ? [
            'recorded_at' => Carbon::parse($row->recorded_at, config('app.timezone')),
            'latitude' => (float) $row->latitude,
            'longitude' => (float) $row->longitude,
        ] : null;
    }

    /**
     * @param  array{recorded_at: Carbon, latitude: float, longitude: float}  $from
     * @param  array{recorded_at: Carbon, latitude: float, longitude: float}  $to
     */
    private function impliedSpeedKmh(array $from, array $to): float
    {
        $hours = abs($to['recorded_at']->diffInSeconds($from['recorded_at'], true)) / 3600;

        if ($hours <= 0) {
            return INF;
        }

        return $this->distanceMeters($from['latitude'], $from['longitude'], $to['latitude'], $to['longitude']) / 1000 / $hours;
    }

    /**
     * @param  array{recorded_at: Carbon, latitude: float, longitude: float, speed_kmh: ?float}  $point
     */
    private function advanceSnapshot(Vehicle $vehicle, array $point): void
    {
        Vehicle::withoutGlobalScopes()
            ->whereKey($vehicle->id)
            ->where(fn ($q) => $q->whereNull('last_location_at')->orWhere('last_location_at', '<', $point['recorded_at']))
            ->update([
                'last_latitude' => $point['latitude'],
                'last_longitude' => $point['longitude'],
                'last_location_at' => $point['recorded_at'],
                'last_speed_kmh' => $point['speed_kmh'],
            ]);
    }

    private function distanceMeters(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 6371000 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }
}

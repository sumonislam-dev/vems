<?php

namespace App\Services\VehicleTracking;

use Carbon\Carbon;
use Throwable;

/**
 * Turns one raw NITS record into a normalised position. The record's field
 * names come from config (services.nits.fields), so no vendor field name is
 * guessed in code. While a field is unmapped, its records are skipped.
 */
class NitsPointMapper
{
    /**
     * @param  array<string, mixed>  $raw
     * @return array{recorded_at: Carbon, latitude: float, longitude: float, speed_kmh: ?float, heading_degrees: ?int}|null
     */
    public function map(array $raw): ?array
    {
        $fields = config('services.nits.fields');

        $latitude = $this->value($raw, $fields['latitude'] ?? null);
        $longitude = $this->value($raw, $fields['longitude'] ?? null);
        $time = $this->timestamp($raw, $fields);

        if (! is_numeric($latitude) || ! is_numeric($longitude) || $time === null) {
            return null;
        }

        $latitude = (float) $latitude;
        $longitude = (float) $longitude;

        if ($latitude < -90 || $latitude > 90 || $longitude < -180 || $longitude > 180) {
            return null;
        }

        try {
            $recordedAt = Carbon::parse((string) $time, config('services.nits.timezone'))
                ->setTimezone(config('app.timezone'));
        } catch (Throwable) {
            return null;
        }

        $speed = $this->value($raw, $fields['speed'] ?? null);
        $heading = $this->value($raw, $fields['heading'] ?? null);

        return [
            'recorded_at' => $recordedAt,
            'latitude' => $latitude,
            'longitude' => $longitude,
            'speed_kmh' => is_numeric($speed) ? $this->toKmh((float) $speed) : null,
            'heading_degrees' => is_numeric($heading) ? ((int) $heading) % 360 : null,
        ];
    }

    /**
     * Whether the field mapping has enough set to map points at all.
     */
    public function isConfigured(): bool
    {
        $fields = config('services.nits.fields');

        return filled($fields['latitude'] ?? null)
            && filled($fields['longitude'] ?? null)
            && filled($fields['time'] ?? null);
    }

    /**
     * The vendor sends the date and the time in separate fields, so they are
     * joined when a date field is mapped. A time alone is used as-is.
     *
     * @param  array<string, mixed>  $raw
     * @param  array<string, mixed>  $fields
     */
    private function timestamp(array $raw, array $fields): ?string
    {
        $time = $this->value($raw, $fields['time'] ?? null);

        if ($time === null || $time === '') {
            return null;
        }

        $date = $this->value($raw, $fields['date'] ?? null);

        return $date !== null && $date !== '' ? trim($date.' '.$time) : (string) $time;
    }

    private function toKmh(float $speed): float
    {
        return config('services.nits.fields.speed_unit') === 'knots'
            ? round($speed * 1.852, 2)
            : round($speed, 2);
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function value(array $raw, ?string $path): mixed
    {
        return $path === null || $path === '' ? null : data_get($raw, $path);
    }
}

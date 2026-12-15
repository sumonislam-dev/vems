<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One GPS point for a vehicle. Append-only: rows are written by
 * VehicleLocationRecorder and never updated, so there is no updated_at.
 */
class VehicleLocation extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'vehicle_id',
        'trip_id',
        'recorded_at',
        'received_at',
        'latitude',
        'longitude',
        'accuracy_meters',
        'speed_kmh',
        'heading_degrees',
        'source',
        'device_id',
        'idempotency_key',
    ];

    protected $casts = [
        'recorded_at' => 'datetime',
        'received_at' => 'datetime',
        'latitude' => 'float',
        'longitude' => 'float',
        'accuracy_meters' => 'float',
        'speed_kmh' => 'float',
        'heading_degrees' => 'integer',
    ];

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}

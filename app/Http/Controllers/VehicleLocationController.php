<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Latest known position of each vehicle, for the live map. Vehicles are
 * limited to the user's zones by the BelongsToZone global scope.
 */
class VehicleLocationController extends Controller implements HasMiddleware
{
    /** A position older than this is shown as stale */
    public const STALE_AFTER_MINUTES = 10;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:view-vehicle-tracking', only: ['index']),
        ];
    }

    public function index(): JsonResponse
    {
        $vehicles = Vehicle::query()
            ->whereNotNull('last_location_at')
            ->orderBy('registration_number')
            ->get(['id', 'registration_number', 'brand', 'model', 'status', 'last_latitude', 'last_longitude', 'last_location_at', 'last_speed_kmh']);

        return response()->json([
            'data' => $vehicles->map(fn (Vehicle $v) => [
                'id' => $v->id,
                'registration_number' => $v->registration_number,
                'name' => trim($v->brand.' '.$v->model),
                'status' => $v->status,
                'latitude' => (float) $v->last_latitude,
                'longitude' => (float) $v->last_longitude,
                'speed_kmh' => $v->last_speed_kmh !== null ? (float) $v->last_speed_kmh : null,
                'last_location_at' => $v->last_location_at->toIso8601String(),
                'is_stale' => $v->last_location_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)),
            ])->values(),
            'generated_at' => now()->toIso8601String(),
        ]);
    }
}

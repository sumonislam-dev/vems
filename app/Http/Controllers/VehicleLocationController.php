<?php

namespace App\Http\Controllers;

use App\Models\Vehicle;
use App\Models\VehicleLocation;
use App\Models\Zone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Live map of vehicle positions (docs/MOBILE_APP_PLAN.md §4A.10). Vehicles
 * are limited to the user's zones by the BelongsToZone global scope.
 */
class VehicleLocationController extends Controller implements HasMiddleware
{
    /** A position older than this is shown as stale */
    public const STALE_AFTER_MINUTES = 10;

    /** Default and largest trail window, in minutes */
    public const TRAIL_MINUTES = 60;

    public static function middleware(): array
    {
        return [
            new Middleware('permission:view-vehicle-tracking', only: ['page', 'index', 'trail']),
        ];
    }

    public function page(): Response
    {
        return Inertia::render('vehicles/tracking', [
            'staleAfterMinutes' => self::STALE_AFTER_MINUTES,
            'zones' => Zone::selectableBy()->map(fn (Zone $z) => [
                'id' => $z->id,
                'name' => $z->name,
            ])->values(),
        ]);
    }

    public function index(): JsonResponse
    {
        $vehicles = Vehicle::query()
            ->with('zone:id,name')
            ->whereNotNull('last_location_at')
            ->orderBy('registration_number')
            ->get(['id', 'registration_number', 'brand', 'model', 'status', 'zone_id', 'last_latitude', 'last_longitude', 'last_location_at', 'last_speed_kmh']);

        return response()->json([
            'data' => $vehicles->map(fn (Vehicle $v) => [
                'id' => $v->id,
                'registration_number' => $v->registration_number,
                'name' => trim($v->brand.' '.$v->model),
                'status' => $v->status,
                'zone_id' => $v->zone_id,
                'zone' => $v->zone?->name,
                'latitude' => (float) $v->last_latitude,
                'longitude' => (float) $v->last_longitude,
                'speed_kmh' => $v->last_speed_kmh !== null ? (float) $v->last_speed_kmh : null,
                'last_location_at' => $v->last_location_at->toIso8601String(),
                'is_stale' => $v->last_location_at->lt(now()->subMinutes(self::STALE_AFTER_MINUTES)),
            ])->values(),
            'generated_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * Recent points for one vehicle, oldest first, for drawing its trail.
     */
    public function trail(Request $request, Vehicle $vehicle): JsonResponse
    {
        $minutes = min(self::TRAIL_MINUTES, max(1, (int) $request->query('minutes', self::TRAIL_MINUTES)));

        $points = VehicleLocation::query()
            ->where('vehicle_id', $vehicle->id)
            ->where('recorded_at', '>=', now()->subMinutes($minutes))
            ->orderBy('recorded_at')
            ->get(['recorded_at', 'latitude', 'longitude', 'speed_kmh']);

        return response()->json([
            'data' => $points->map(fn (VehicleLocation $p) => [
                'recorded_at' => $p->recorded_at->toIso8601String(),
                'latitude' => $p->latitude,
                'longitude' => $p->longitude,
                'speed_kmh' => $p->speed_kmh,
            ])->values(),
        ]);
    }
}

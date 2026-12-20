<?php

namespace App\Http\Controllers;

use App\Services\VehicleTracking\TripVehicleLocationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;

/**
 * Web endpoint for the position of a trip's vehicle (the trip page's map).
 * The rules live in TripVehicleLocationService, shared with the mobile API.
 */
class TripVehicleLocationController extends Controller implements HasMiddleware
{
    public function __construct(private TripVehicleLocationService $locations) {}

    public static function middleware(): array
    {
        return [
            new Middleware('permission:track-trip-vehicle', only: ['show']),
        ];
    }

    public function show(Request $request, int $trip): JsonResponse
    {
        return response()->json($this->locations->forUser($trip, $request->user()));
    }
}

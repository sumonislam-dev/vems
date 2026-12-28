<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/**
 * Lets the mobile app check that an address typed on its login screen is a
 * VEMS server before saving it. Public, and says nothing about the data.
 */
class PingController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['app' => 'vems', 'api' => 'v1']);
    }
}

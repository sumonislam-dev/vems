<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\DeviceToken;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * The phone's Expo push token. The app sends it after login and on every
 * start (which also updates last_seen_at). A token is tied to the login that
 * sent it: logout, an expired login or a deactivated account removes it, so
 * a phone stops getting pushes once nobody is logged in on it.
 *
 * A token already registered to someone else moves to the current user (the
 * phone changed hands).
 */
class DeviceController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'token' => ['required', 'string', 'max:255', 'regex:/^Expo(nent)?PushToken\[[^\]]+\]$/'],
            'platform' => ['required', Rule::in(DeviceToken::PLATFORMS)],
            'device_name' => 'nullable|string|max:255',
        ], [
            'token.regex' => 'This is not an Expo push token.',
        ]);

        $accessToken = $request->user()->currentAccessToken();

        $device = DeviceToken::updateOrCreate(['token' => $validated['token']], [
            'user_id' => $request->user()->id,
            'personal_access_token_id' => $accessToken instanceof PersonalAccessToken && is_numeric($accessToken->getKey())
                ? $accessToken->getKey()
                : null,
            'platform' => $validated['platform'],
            'device_name' => $validated['device_name'] ?? null,
            'last_seen_at' => now(),
        ]);

        return response()->json([
            'data' => [
                'id' => $device->id,
                'platform' => $device->platform,
                'device_name' => $device->device_name,
                'last_seen_at' => $device->last_seen_at?->toIso8601String(),
            ],
        ], $device->wasRecentlyCreated ? 201 : 200);
    }

    /** Stop pushes to this phone (the user turned notifications off) */
    public function destroy(Request $request): Response
    {
        $validated = $request->validate(['token' => 'required|string|max:255']);

        $request->user()->deviceTokens()->where('token', $validated['token'])->delete();

        return response()->noContent();
    }
}

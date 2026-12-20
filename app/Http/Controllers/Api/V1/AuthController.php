<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Resources\Api\V1\UserResource;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Mobile app login with Sanctum tokens (docs/MOBILE_APP_PLAN.md §6.2).
 * The app sends the token as "Authorization: Bearer <token>".
 */
class AuthController extends Controller
{
    public function login(LoginRequest $request): JsonResponse
    {
        $user = $request->authenticatedUser();

        $expiresAt = now()->addMinutes((int) config('sanctum.expiration'));
        $token = $user->createToken((string) $request->input('device_name'), ['*'], $expiresAt);

        // Same record as a web login: last_login_* and the activity log
        event(new Login('sanctum', $user, false));

        return response()->json([
            'token' => $token->plainTextToken,
            'token_type' => 'Bearer',
            'expires_at' => $expiresAt->toIso8601String(),
            ...$this->profile($request, $user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        return response()->json($this->profile($request, $request->user()));
    }

    /**
     * Log out this device only: its token stops working. Other phones the
     * user is logged in on are not affected.
     */
    public function logout(Request $request): Response
    {
        $request->user()->currentAccessToken()->delete();

        return response()->noContent();
    }

    /**
     * The user plus their roles and permissions, the same lists the web gets
     * from HandleInertiaRequests. The app uses them to decide which screens
     * to show; the server still checks every request.
     */
    private function profile(Request $request, User $user): array
    {
        return [
            'user' => UserResource::make($user->loadMissing('department'))->resolve($request),
            'roles' => $user->getRoleNames()->values()->all(),
            'permissions' => $user->getAllPermissions()->pluck('name')->values()->all(),
        ];
    }
}

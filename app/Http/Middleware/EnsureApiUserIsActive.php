<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The API version of EnsureUserIsActive: a user deactivated or suspended
 * after logging in on the mobile app loses all their tokens on their next
 * request, and the app is told to go back to the login screen (401).
 */
class EnsureApiUserIsActive
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $user->status !== 'active') {
            $user->tokens()->delete();

            return response()->json(['message' => EnsureUserIsActive::MESSAGE], 401);
        }

        return $next($request);
    }
}

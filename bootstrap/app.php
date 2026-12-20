<?php

use App\Exceptions\AttendanceActionException;
use App\Exceptions\TripActionException;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\HandleAppearance;
use App\Http\Middleware\HandleInertiaRequests;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\AddLinkHeadersForPreloadedAssets;
use Illuminate\Http\Request;
use Spatie\Permission\Middleware\PermissionMiddleware;
use Spatie\Permission\Middleware\RoleMiddleware;
use Spatie\Permission\Middleware\RoleOrPermissionMiddleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->encryptCookies(except: ['appearance', 'sidebar_state']);

        $middleware->web(append: [
            EnsureUserIsActive::class,
            HandleAppearance::class,
            HandleInertiaRequests::class,
            AddLinkHeadersForPreloadedAssets::class,
        ]);

        $middleware->alias([
            'role' => RoleMiddleware::class,
            'permission' => PermissionMiddleware::class,
            'role_or_permission' => RoleOrPermissionMiddleware::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // The mobile API always answers in JSON (401, 403, 404, 422, ...), even
        // when the app forgets the Accept header. Web pages are unchanged.
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/v1/*') || $request->expectsJson()
        );

        // A trip or attendance action the rules refuse ("Trip cannot be started
        // in current status.", ...). Web controllers catch it themselves and flash the
        // message; in the API it becomes a 422 with that message.
        $exceptions->render(function (TripActionException|AttendanceActionException $e, Request $request) {
            if ($request->is('api/v1/*')) {
                return response()->json(['message' => $e->getMessage()], 422);
            }
        });
    })->create();

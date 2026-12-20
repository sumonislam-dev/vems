<?php

use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Middleware\EnsureApiUserIsActive;
use Illuminate\Support\Facades\Route;

/*
| Mobile app API (docs/MOBILE_APP_PLAN.md §6). Every URL starts with /api/v1,
| answers in JSON only, and authenticates with a Sanctum bearer token.
|
| The older /api/stops, /api/geocoding/... routes in web.php are session
| helpers for the web pages, not part of this API.
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    // The login request also locks one username after 5 failed tries; this
    // limits how fast one address can try different usernames.
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', EnsureApiUserIsActive::class])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');
    });
});

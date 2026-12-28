<?php

use App\Http\Controllers\Api\V1\AttendanceController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ComplaintController;
use App\Http\Controllers\Api\V1\DeviceController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PingController;
use App\Http\Controllers\Api\V1\TripController;
use App\Http\Controllers\Api\V1\TripOptionsController;
use App\Http\Controllers\Api\V1\TripPassengerController;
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
    // The app checks a server address with this before saving it
    Route::get('ping', PingController::class)->middleware('throttle:30,1')->name('ping');

    // The login request also locks one username after 5 failed tries; this
    // limits how fast one address can try different usernames.
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:10,1')
        ->name('auth.login');

    Route::middleware(['auth:sanctum', EnsureApiUserIsActive::class, 'throttle:120,1'])->group(function () {
        Route::get('auth/me', [AuthController::class, 'me'])->name('auth.me');
        Route::post('auth/logout', [AuthController::class, 'logout'])->name('auth.logout');

        // This phone's push token; removed again on logout
        Route::post('devices', [DeviceController::class, 'store'])->name('devices.store');
        Route::delete('devices', [DeviceController::class, 'destroy'])->name('devices.destroy');

        // In-app notifications (the web's bell)
        Route::prefix('notifications')->name('notifications.')->middleware('permission:view-notifications')->group(function () {
            Route::get('/', [NotificationController::class, 'index'])->name('index');
            Route::post('read-all', [NotificationController::class, 'markAllAsRead'])->name('read-all');
            Route::post('{id}/read', [NotificationController::class, 'markAsRead'])->name('read');
        });

        // Trips: same permissions as the web routes. Who may act on which
        // trip is checked again per trip in the services.
        Route::middleware('permission:view-trips|view-own-trips')->group(function () {
            Route::get('trips', [TripController::class, 'index'])->name('trips.index');
            Route::get('trips/{trip}', [TripController::class, 'show'])->whereNumber('trip')->name('trips.show');
        });

        // Trip requests: one trip on one date, saved as pending for approval
        Route::middleware('permission:create-trips')->group(function () {
            Route::get('trips/options', [TripOptionsController::class, 'index'])->name('trips.options');
            Route::get('trips/options/passengers', [TripOptionsController::class, 'passengers'])->name('trips.options.passengers');
            Route::post('trips', [TripController::class, 'store'])->name('trips.store');
        });

        // Approvals: approve-trips for every trip, a department head for their
        // own departments' trips (checked per trip in TripStateService)
        Route::get('approvals', [TripController::class, 'approvals'])
            ->middleware('permission:approve-trips|reject-trips|approve-department-trips')
            ->name('approvals.index');
        Route::post('trips/{trip}/approve', [TripController::class, 'approve'])
            ->middleware('permission:approve-trips|approve-department-trips')
            ->name('trips.approve');
        Route::post('trips/{trip}/reject', [TripController::class, 'reject'])
            ->middleware('permission:reject-trips|approve-department-trips')
            ->name('trips.reject');

        Route::post('trips/{trip}/start', [TripController::class, 'start'])->name('trips.start');
        Route::post('trips/{trip}/complete', [TripController::class, 'complete'])->name('trips.complete');
        Route::get('trips/{trip}/vehicle-location', [TripController::class, 'vehicleLocation'])
            ->whereNumber('trip')
            ->middleware('permission:track-trip-vehicle')
            ->name('trips.vehicle-location');

        // Passengers on a trip
        Route::prefix('trips/{trip}/passengers/{tripPassenger}')->name('trips.passengers.')->group(function () {
            Route::post('check-in', [TripPassengerController::class, 'checkIn'])
                ->middleware('permission:capture-passenger-attendance|capture-own-trip-attendance')
                ->name('check-in');
            Route::post('check-out', [TripPassengerController::class, 'checkOut'])
                ->middleware('permission:capture-passenger-attendance|capture-own-trip-attendance')
                ->name('check-out');
            Route::post('no-show', [TripPassengerController::class, 'noShow'])
                ->middleware('permission:capture-passenger-attendance')
                ->name('no-show');
        });

        // The user's own attendance day. It opens from a trip check-in above,
        // so there is no attendance check-in.
        Route::prefix('attendance')->name('attendance.')->middleware('permission:capture-own-attendance')->group(function () {
            Route::get('today', [AttendanceController::class, 'today'])->name('today');
            Route::get('history', [AttendanceController::class, 'history'])->name('history');
            Route::post('break-start', [AttendanceController::class, 'breakStart'])->name('break-start');
            Route::post('break-end', [AttendanceController::class, 'breakEnd'])->name('break-end');
            Route::post('check-out', [AttendanceController::class, 'checkOut'])->name('check-out');
        });

        // Complaints and feedback about a trip. Handling them stays on the web.
        Route::prefix('complaints')->name('complaints.')->group(function () {
            Route::middleware('permission:create-complaints')->group(function () {
                Route::get('options', [ComplaintController::class, 'options'])->name('options');
                Route::post('/', [ComplaintController::class, 'store'])->name('store');
            });
            Route::middleware('permission:view-complaints|view-own-complaints')->group(function () {
                Route::get('/', [ComplaintController::class, 'index'])->name('index');
                Route::get('{complaint}', [ComplaintController::class, 'show'])->whereNumber('complaint')->name('show');
            });
        });
    });
});

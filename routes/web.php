<?php

use App\Http\Controllers\ActiveZoneController;
use App\Http\Controllers\ActivityLogController;
use App\Http\Controllers\AnalyticsReportController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DriverController;
use App\Http\Controllers\FactoryController;
use App\Http\Controllers\GeocodingController;
use App\Http\Controllers\LogisticsController;
use App\Http\Controllers\MonthlyVehicleReportController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\StopController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\TripFeedbackController;
use App\Http\Controllers\TripFeedbackStateController;
use App\Http\Controllers\TripImportController;
use App\Http\Controllers\TripPassengerController;
use App\Http\Controllers\TripStateController;
use App\Http\Controllers\TripVehicleLocationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\UserGroupController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\VehicleDowntimeController;
use App\Http\Controllers\VehicleLocationController;
use App\Http\Controllers\VehicleRouteController;
use App\Http\Controllers\VendorController;
use App\Http\Controllers\ZoneController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| Here is where you can register web routes for your application. These
| routes are loaded by the RouteServiceProvider within a group which
| contains the "web" middleware group. Now create something great!
|
*/

Route::get('/', function () {
    return Inertia::render('welcome', [
        'canLogin' => Route::has('login'),
        'canRegister' => Route::has('register'),
        'laravelVersion' => Application::VERSION,
        'phpVersion' => PHP_VERSION,
    ]);
})->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    Route::middleware('permission:view-notifications')->group(function () {
        Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.read');
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead'])->name('notifications.read-all');
    });

    Route::patch('/active-zone', [ActiveZoneController::class, 'update'])->name('active-zone.update');

    // Private documents (NID, licences, vehicle/vendor papers), permission-checked
    Route::get('users/{user}/documents/{field}', [DocumentController::class, 'user'])
        ->whereIn('field', DocumentController::USER_FIELDS)->name('users.document');
    Route::get('vehicles/{vehicle}/documents/{field}', [DocumentController::class, 'vehicle'])
        ->whereIn('field', DocumentController::VEHICLE_FIELDS)->name('vehicles.document');
    Route::get('vendors/{vendor}/documents/{field}', [DocumentController::class, 'vendor'])
        ->whereIn('field', DocumentController::VENDOR_FIELDS)->name('vendors.document');

    Route::patch('/factories/{factory}/restore', [FactoryController::class, 'restore'])
        ->withTrashed()->name('factories.restore');
    Route::resource('factories', FactoryController::class);

    Route::resource('vehicles', VehicleController::class);
    Route::get('vehicles-export', [VehicleController::class, 'export'])->name('vehicles.export');
    Route::post('vehicles-bulk-status', [VehicleController::class, 'bulkUpdateStatus'])->name('vehicles.bulk-status');
    Route::post('vehicles/{vehicle}/downtimes', [VehicleDowntimeController::class, 'store'])->name('vehicles.downtimes.store');
    Route::put('vehicles/{vehicle}/downtimes/{downtime}', [VehicleDowntimeController::class, 'update'])->name('vehicles.downtimes.update');
    Route::post('vehicles/{vehicle}/downtimes/{downtime}/end', [VehicleDowntimeController::class, 'end'])->name('vehicles.downtimes.end');
    Route::delete('vehicles/{vehicle}/downtimes/{downtime}', [VehicleDowntimeController::class, 'destroy'])->name('vehicles.downtimes.destroy');
    Route::post('/vehicles/{vehicle}/assign-driver', [VehicleController::class, 'assignDriver'])->name('vehicles.assign-driver');
    Route::get('/vehicles-tracking', [VehicleLocationController::class, 'page'])->name('vehicles.tracking');
    Route::get('/vehicles-locations', [VehicleLocationController::class, 'index'])->name('vehicles.locations');
    Route::get('/vehicles-locations/{vehicle}/trail', [VehicleLocationController::class, 'trail'])->name('vehicles.trail');
    Route::get('/trips/{trip}/vehicle-location', [TripVehicleLocationController::class, 'show'])->name('trips.vehicle-location');

    Route::resource('vendors', VendorController::class);

    Route::resource('users', UserController::class);
    Route::post('/users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
    Route::post('/users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
    Route::get('/drivers/{driver}/assignable-vehicles', [DriverController::class, 'assignableVehicles'])->name('drivers.assignable-vehicles');
    Route::get('/drivers-export', [DriverController::class, 'export'])->name('drivers.export');
    Route::post('/drivers-import', [DriverController::class, 'import'])->name('drivers.import');
    Route::get('/drivers-import-template', [DriverController::class, 'importTemplate'])->name('drivers.import-template');
    Route::post('/drivers-bulk-status', [DriverController::class, 'bulkUpdateStatus'])->name('drivers.bulk-status');
    // Hyphenated (not nested under /users/) to avoid colliding with the
    // users resource's GET /users/{user} route registered above — a nested
    // /users/export would route-model-bind a User with id "export" and
    // 404 before ever reaching this route (see the vehicles-export /
    // drivers-export routes for the same pattern).
    Route::get('/users-export', [UserController::class, 'export'])->name('users.export');
    Route::post('/users-import', [UserController::class, 'import'])->name('users.import');
    Route::get('/users-import-template', [UserController::class, 'importTemplate'])->name('users.import-template');

    // Driver management routes (filtered view of users)
    Route::resource('drivers', DriverController::class);

    // User Groups management routes
    Route::resource('user-groups', UserGroupController::class);
    Route::post('/user-groups/{userGroup}/add-members', [UserGroupController::class, 'addMembers'])->name('user-groups.add-members');
    Route::delete('/user-groups/{userGroup}/members/{user}', [UserGroupController::class, 'removeMember'])->name('user-groups.remove-member');
    Route::get('/user-groups/{userGroup}/available-users', [UserGroupController::class, 'availableUsers'])->name('user-groups.available-users');

    // Logistics management routes
    Route::resource('logistics', LogisticsController::class);
    Route::patch('/logistics/{logistic}/toggle-lock', [LogisticsController::class, 'toggleLock'])->name('logistics.toggle-lock');

    // Zone management routes
    Route::resource('zones', ZoneController::class)->except(['show']);
    Route::patch('/zones/{zone}/toggle-status', [ZoneController::class, 'toggleStatus'])->name('zones.toggle-status');

    // Department management routes
    Route::resource('departments', DepartmentController::class);
    Route::patch('/departments/{department}/toggle-status', [DepartmentController::class, 'toggleStatus'])->name('departments.toggle-status');
    // Hyphenated for the same reason as users-export/users-import above —
    // avoids colliding with departments.show's GET /departments/{department}.
    Route::get('/departments-export', [DepartmentController::class, 'export'])->name('departments.export');
    Route::post('/departments-import', [DepartmentController::class, 'import'])->name('departments.import');

    // Route management routes
    Route::resource('routes', VehicleRouteController::class);

    // Stop management routes
    Route::resource('stops', StopController::class)->except(['show']);

    // Stop management API routes (inline create/lookup used by searchable
    // selects and the map picker — not the admin CRUD above)
    Route::middleware('throttle:60,1')->group(function () {
        Route::get('/api/stops', [StopController::class, 'apiIndex'])->name('api.stops.index');
        Route::post('/api/stops', [StopController::class, 'apiStore'])->name('api.stops.store');
        Route::get('/api/geocoding/search', [GeocodingController::class, 'search'])->name('api.geocoding.search');
    });

    // Trip management routes
    Route::post('/trips/recurring', [TripController::class, 'storeRecurring'])->name('trips.store-recurring');
    Route::get('/trips/passenger-events', [TripController::class, 'passengerEvents'])->name('trips.passenger-events');
    // Hyphenated like users-import: /trips/import would hit the trips/{trip} route
    Route::post('/trips-import', [TripImportController::class, 'store'])->name('trips.import');
    Route::get('/trips-import-template', [TripImportController::class, 'template'])->name('trips.import-template');
    Route::resource('trips', TripController::class);

    // Reports routes
    Route::get('/reports', [ReportController::class, 'index'])->name('reports.index');
    Route::get('/reports/export', [ReportController::class, 'export'])->name('reports.export');
    Route::get('/reports/monthly-vehicle', [MonthlyVehicleReportController::class, 'index'])->name('reports.monthly-vehicle');
    Route::get('/reports/monthly-vehicle/export', [MonthlyVehicleReportController::class, 'export'])->name('reports.monthly-vehicle.export');
    Route::get('/reports/{report}', [AnalyticsReportController::class, 'show'])
        ->whereIn('report', array_keys(AnalyticsReportController::REPORTS))->name('reports.analytics');
    Route::get('/reports/{report}/export', [AnalyticsReportController::class, 'export'])
        ->whereIn('report', array_keys(AnalyticsReportController::REPORTS))->name('reports.analytics.export');

    // Trip state routes
    Route::post('/trips/bulk-approve', [TripStateController::class, 'bulkApprove'])->name('trips.bulk-approve');
    Route::post('/trips/{trip}/approve', [TripStateController::class, 'approve'])->name('trips.approve');
    Route::post('/trips/{trip}/reject', [TripStateController::class, 'reject'])->name('trips.reject');
    Route::post('/trips/{trip}/start', [TripStateController::class, 'start'])->name('trips.start');
    Route::post('/trips/{trip}/complete', [TripStateController::class, 'complete'])->name('trips.complete');
    Route::post('/trips/{trip}/cancel', [TripStateController::class, 'cancel'])->name('trips.cancel');
    Route::post('/trips/{trip}/reassign-vehicle', [TripController::class, 'reassignVehicle'])->name('trips.reassign-vehicle');
    Route::post('/trip-recurring-groups/{group}/cancel', [TripStateController::class, 'cancelSeries'])->name('trip-recurring-groups.cancel');

    // Trip passenger routes
    Route::post('/trips/{trip}/passengers/{tripPassenger}/check-in', [TripPassengerController::class, 'checkIn'])->name('trips.passengers.check-in');
    Route::post('/trips/{trip}/passengers/{tripPassenger}/check-out', [TripPassengerController::class, 'checkOut'])->name('trips.passengers.check-out');
    Route::post('/trips/{trip}/passengers/{tripPassenger}/no-show', [TripPassengerController::class, 'markNoShow'])->name('trips.passengers.no-show');
    Route::post('/trips/{trip}/passengers/{tripPassenger}/events/{tripPassengerEvent}/correct', [TripPassengerController::class, 'correctEvent'])->name('trips.passengers.events.correct');

    // Employee attendance routes
    Route::get('/attendance', [AttendanceController::class, 'index'])->name('attendance.index');
    Route::post('/attendance/check-in', [AttendanceController::class, 'checkIn'])->name('attendance.check-in');
    Route::post('/attendance/check-out', [AttendanceController::class, 'checkOut'])->name('attendance.check-out');
    Route::post('/attendance/break-start', [AttendanceController::class, 'breakStart'])->name('attendance.break-start');
    Route::post('/attendance/break-end', [AttendanceController::class, 'breakEnd'])->name('attendance.break-end');
    Route::get('/attendance/reports', [AttendanceController::class, 'reports'])->name('attendance.reports');
    Route::get('/attendance/reports/export', [AttendanceController::class, 'exportReports'])->name('attendance.reports.export');
    Route::post('/attendance/events/{event}/correct', [AttendanceController::class, 'correctEvent'])->name('attendance.events.correct');

    // Trip feedback & complaints routes
    Route::resource('complaints', TripFeedbackController::class)->except(['edit', 'update']);
    Route::post('/complaints/{complaint}/assign', [TripFeedbackStateController::class, 'assign'])->name('complaints.assign');
    Route::post('/complaints/{complaint}/resolve', [TripFeedbackStateController::class, 'resolve'])->name('complaints.resolve');
    Route::post('/complaints/{complaint}/close', [TripFeedbackStateController::class, 'close'])->name('complaints.close');
    Route::post('/complaints/{complaint}/reopen', [TripFeedbackStateController::class, 'reopen'])->name('complaints.reopen');

    // Role management routes (permissions are managed per-role here, not
    // through a standalone Permissions CRUD)
    Route::resource('roles', RoleController::class);

    // Activity / audit log viewer
    Route::get('/activity-logs', [ActivityLogController::class, 'index'])->name('activity-logs.index');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';

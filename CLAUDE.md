# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## Project overview

VEMS is a Vehicle/Employee Management System built on the Laravel + React starter kit: **Laravel 13** (PHP 8.2) backend with **Inertia.js 3** driving a **React 19 + TypeScript** frontend (web controllers return `Inertia::render()` with page props). A separate JSON API under `/api/v1`, with Sanctum tokens, serves the mobile app (see "Mobile API" below). Styling is Tailwind v4 with shadcn/ui-style components. Auth/RBAC uses `spatie/laravel-permission`.

Core domain: trip/transport management for a company fleet — vehicles, drivers (who are just `User` records), routes/stops, vendors, factories, departments, and a fairly elaborate trip lifecycle with audit logging, recurring trips, passenger check-in/out, and vehicle/route reassignment history.

## Commands

**Local dev** (runs PHP server + queue listener + Vite together):
```bash
composer dev
```
For SSR: `composer dev:ssr`.

**Backend only:**
```bash
php artisan serve
php artisan migrate            # apply migrations (MySQL in dev, see .env)
php artisan migrate:fresh --seed
php artisan test                # or: composer test / vendor/bin/pest
php artisan test --filter=TestName
vendor/bin/pest tests/Feature/DriverEnforcementTest.php   # single file
vendor/bin/pint                 # PHP code style (Laravel Pint)
```
Tests run against an in-memory SQLite DB (`phpunit.xml`), not the dev MySQL DB — no setup needed to run the suite.

**Frontend only:**
```bash
npm run dev                     # Vite dev server
npm run build                   # production build
npm run build:ssr
npm run lint                    # eslint --fix
npm run format / format:check   # prettier
npm run types                   # tsc --noEmit
```

**Permissions/roles bootstrap** (creates roles + permissions, assigns Super Admin to first user):
```bash
php artisan setup:permissions
```
**Fresh install / production:** `php artisan db:seed` creates only roles, permissions, zones and the real departments (`DepartmentSeeder`) in production (demo data is local-only); create the first admin with `php artisan vems:create-admin`. See `docs/DEPLOYMENT.md` (env, cron, queue worker, backups).

**Scheduled jobs** (`routes/console.php`, times Asia/Dhaka; needs a `schedule:run` cron): `vems:expiry-reminders` (07:00, vehicle documents incl. route permit and driving licences, on milestone days only), `vems:trips-needing-attention` (07:30, overdue/long-running trips, notify only), spatie/laravel-backup (`backup:clean`/`run`/`monitor`, nightly, to the `backups` disk), and `sanctum:prune-expired` (02:30, deletes expired mobile app tokens).

`setup:permissions` makes the database match `RolePermissionSeeder` exactly, so it deletes or revokes anything not listed. On a live database use the add-only `php artisan permissions:update` (`--dry-run` to preview): it adds new permissions and roles and grants seeded roles their newly listed permissions, but never deletes or revokes anything.
## Architecture

### Request flow
Every page is a Laravel route (`routes/web.php`, plus `routes/auth.php` / `routes/settings.php`) handled by a controller that calls `Inertia::render('pages/path', [...props])`. There is no client-side router or fetch-based API for CRUD — Inertia forms (`useForm` + `post`/`put`) submit directly to these routes. A handful of plain JSON endpoints exist under `/api/*` (e.g. `/api/stops`, `/api/drivers/available`) for autocomplete/lookup use from React components. These are session routes for the web pages, not the mobile API.

### Mobile API
`routes/api.php` serves the mobile app under `/api/v1` (JSON only, `auth:sanctum` bearer tokens, `EnsureApiUserIsActive`). Controllers are in `app/Http/Controllers/Api/V1`, responses go through `app/Http/Resources/Api/V1`, tests are in `tests/Feature/Api/V1`. Login (`POST /api/v1/auth/login`) reuses the web `LoginRequest` rules; tokens last `SANCTUM_EXPIRATION` minutes (30 days by default). Trip rules the web and the app share live in services, not controllers: `TripStateService` (approve, reject, start, complete, cancel), `PassengerAttendanceService` (passenger check-in/out, no-show, corrections), `AttendanceService` (the user's own day: today's status, breaks, day check-out, history), `ComplaintService` (filing complaints, which trips, who sees them) and `VehicleTracking\TripVehicleLocationService`. They throw `TripActionException` (`AttendanceActionException` for attendance) for refused actions; web controllers turn that into a flash message, and in the API `bootstrap/app.php` renders it as a 422. Their `mayStartOrComplete()` / `mayManage()` checks also fill the `actions` flags in `TripDetailResource`, so the app's buttons match what the server allows. Passenger actions with a repeated `idempotency_key` return the original event (the app's offline retry). Put new rules in the service so both get them. Scope and plan: `docs/MOBILE_APP_PLAN.md`, `docs/MOBILE_APP_DEVELOPMENT.md`. The app itself is an Expo project in `mobile/` with its own `package.json`, lint and typecheck (see `mobile/README.md`); the web's ESLint and Prettier ignore it.

`HandleInertiaRequests` (`app/Http/Middleware/HandleInertiaRequests.php`) shares `auth.user`, `auth.permissions`, `auth.roles`, flash messages, and Ziggy route data on every request — this is how the frontend gets the current user's roles/permissions without a separate call.

### Auth & permissions
- Roles/permissions via `spatie/laravel-permission` (`Role`, `Permission` models, `HasRoles` trait on `User`).
- `AppServiceProvider::boot()` registers a global `Gate::before` that short-circuits to `true` for `hasRole('super-admin')`. Roles are seeded lowercase-kebab (`super-admin`, `admin`, `transport-manager`, `management`, `department-head`, `employee`, `driver` — see `RolePermissionSeeder`, the single source of truth for both `php artisan setup:permissions` and `db:seed`). Running it deletes any role or permission it doesn't list.
- Authorization is permission-based: controllers declare `permission:*` middleware (`HasMiddleware`), and the frontend hides actions with `useCan()`.
- Permission names follow `verb-resource` (`view-users`, `edit-vehicles`, etc.), defined in `RolePermissionSeeder`. `super-admin`/`admin` get every permission; `transport-manager` runs trips/fleet/drivers/vendors/reports without user, role or zone administration; `management` is read-only oversight; `department-head` approves/rejects only trips of departments they head (`departments.head_id`, permission `approve-department-trips`, see `User::canApproveTrip()`); `employee`/`driver` get a scoped-down subset for their day-to-day flows. Exports/imports have their own `export-*`/`import-*` permissions, and changing a user's roles needs `manage-user-roles`.

### Reports
`ReportController` (Trip Report) and `MonthlyVehicleReportController` (Monthly Vehicle Report) are bespoke. Other reports subclass `App\Services\Reports\AnalyticsReport` (a summary plus generic table sections) and are registered in `AnalyticsReportController::REPORTS`. That one controller serves the page (`reports/analytics.tsx`), Excel (`AnalyticsReportExport`) and PDF (`exports/analytics-report-pdf`) for all of them. The app runs on `Asia/Dhaka` time (`config('app.timezone')`, so `today()` matches the users' day). Parse trip schedules (date + time) with `Carbon::parse($date.' '.$time, config('app.local_timezone'))`. `TripDrivers` resolves who drove a trip from the vehicle's assignment history.

### Notifications
In-app (database channel, the navbar bell). Workflow events go through `App\Services\TripNotifier` (new request → approvers + department head, approved without vehicle → Logistics, vehicle assigned, cancelled, new complaint). Recipients come from `App\Support\NotificationRecipients::withPermission()`: active users with the permission who can see the record's zone. The actor is never notified. Generic messages use `App\Notifications\AlertNotification` (its optional `$context`, e.g. `trip_id`, tells the mobile app which screen to open). `AlertNotification`, `TripStatusUpdated` and `ComplaintAssigned` are also pushed to the user's phones: `ExpoPushChannel` sends to their `device_tokens` (registered by `POST /api/v1/devices`, removed on logout) through the queued `SendExpoPushNotifications` job, which deletes tokens Expo reports as unregistered. `PUSH_ENABLED=false` turns pushes off. A new notification class pushes too if it uses the `PushesToDevices` trait and adds `ExpoPushChannel::class` to `via()`.

### Users, drivers, vendors
There is no separate `Driver` model — drivers are `User` rows with `user_type` `driver` (other types: `employee`, `admin`) and a `driver_status` enum (`available`, `on_trip`, etc.). `User::isDriver()`, `scopeDrivers`, `scopeAvailableDrivers`, `canDrive()` encode the driver-specific rules (license expiry, status). `DriverController` is a thin, filtered view over the same `users` table/`UserController` logic (same Form Requests, same table) rather than a distinct resource. Transport managers are office staff, not drivers: `employee` accounts with the `transport-manager` role (the old `transport_manager` user type is gone), so they're listed under Users, not Drivers.

Sensitive uploads (NID/licence scans, vehicle and vendor papers) are stored on the private `local` disk via `App\Support\PrivateDocument` and served only through `DocumentController`'s permission-checked `*.document` routes; profile photos stay on the `public` disk. Vehicles and factories are soft-deleted, and history relations use `withTrashed()`.

`Vendor` / `VendorContactPerson` model an external vendor org; `users.vendor_id` links a user (e.g. an outsourced driver) to a `Vendor`.

`UserController` and `DriverController` share the same Form Requests (`StoreUserRequest` / `UpdateUserRequest`).

### Trips (the core domain)
`Trip` (`app/Models/Trip.php`) is the largest model and centers a web of related tables:

- `trip_passengers` — passengers with pickup/dropoff stops and status (`trip_passenger_events` records check-in/check-out/no-show events, handled by `TripPassengerController`).
- `trip_stops` — ordered stops per trip (`ordered()`/`destinations()` scopes), optionally linked to a `Factory`.
- `trip_vehicle_assignments` / `trip_route_assignments` — append-only history of vehicle/route reassignment, each with an `is_current` flag; `currentVehicleAssignment()`/`currentRouteAssignment()` pull the latest. `TripObserver` writes both histories whenever `vehicle_id`/`vehicle_route_id` change (on create or update), so saving the trip is enough; to attach a reason/notes, use the vehicle-reassign endpoint or `Trip::assignRoute()`.
- `trip_audit_logs` — append-only change log. **Trip's `static::updating` boot hook auto-logs every dirty attribute on every save** (except `updated_at`), so any `$trip->update([...])` — even incidental ones — creates an audit row. Bear this in mind when writing bulk-update code or backfills.
- `trip_recurring_groups` — a trip created with a date range creates one `Trip` row per day, all linked via `recurring_group_id` (see `recurring_start_date`/`recurring_end_date`). This is simpler than the "weekly pattern" design described in some of the `docs/` planning docs — the *actual* implementation is the date-range/group approach.
- `trip_logistics`, `factory_trip`, `department_trip` — many-to-many pivots (logistics coordinators, factories visited, multi-department headcount split).
- Trip requests are made **without a vehicle**: only users with `assign-vehicles` (Logistics) may pick one, at creation or later via the reassign-vehicle endpoint (a first assignment needs no reason). A trip can't be started until it has a vehicle.
- Status lifecycle is `pending → approved → assigned → in_progress → completed`, with `rejected`/`cancelled` as terminal off-ramps — enforced by `Trip::canTransitionTo()`/`transitionTo()`. Statuses, transitions and common groups (`open()`, `upcoming()`, `dropped()`) live in `App\Enums\TripStatus`; `trips.status` stays a plain string (not cast), so compare with `TripStatus::X->value`. Passenger, vehicle and complaint statuses reuse some of the same words but are not trip statuses. State-changing endpoints (`approve`, `reject`, `start`, `complete`, `cancel`) live in `TripStateController`, not `TripController`. `TripObserver` auto-sets `start_time`/`end_time` and flips `is_completed`/`status` together, so update those fields through the model methods (`startTrip()`, `completeTrip()`, `cancel()`) instead of raw attribute writes where possible.

### Routes, stops, vehicles
`VehicleRoute` has many `RouteStop` (pivot with ordering + per-leg distance), which reference `Stop`. `resources/js/lib/distance-calculator.ts` + `geolib` compute distances client-side for the Leaflet-based map picker (`MapStopPicker`, `components/MapStopPicker.tsx`). `Vehicle` has a driver assignment history via `VehicleDriverAssignment` (mirrors the trip vehicle-assignment pattern), tracked by `VehicleObserver`.

### Frontend structure
- `resources/js/pages/<resource>/{index,create,edit,show}.tsx` — one folder per resource, matching controller resource routes.
- `resources/js/components/ui/` — shadcn-style primitives (`components.json` configures the shadcn aliases: `@/components`, `@/components/ui`, `@/lib`, `@/hooks`). Domain-specific components (trip attendance, passenger selection, etc.) live directly in `resources/js/components/`, not under `ui/`.
- `resources/js/base-components/` — higher-level reusable patterns shared across resource pages: `base-data-table.tsx`, `base-form.tsx`, `advanced-form.tsx`, `base-export-button.tsx`, `base-multi-select.tsx`, `page-header.tsx`. Prefer extending/reusing these over hand-rolling a new table/form per resource.
- `resources/js/types/` — hand-written TS interfaces mirroring backend models (`trip.ts`, `user.ts`, `vehicle.ts`, etc.), not auto-generated from PHP.
- Path alias `@/*` → `resources/js/*` (see `tsconfig.json` and `vite.config.ts`).
- Excel import/export uses `maatwebsite/excel` server-side (see `*.export`/`*.import` routes on Users/Departments/Vehicles/Drivers); PDF via `barryvdh/laravel-dompdf`. Trips are imported by `TripsImport` (`TripImportController`, permission `import-trips`): each row is saved through `App\Services\TripCreator`, the same service the trip form uses, so new trip-creation rules belong there.

### Database
Dev/prod uses MySQL (`DB_DATABASE=vems`); the test suite runs against in-memory SQLite regardless of `.env` (`phpunit.xml` overrides `DB_CONNECTION`/`DB_DATABASE`). Queue/cache default to `database` driver, mail to `log`.

### `docs/*.md` planning docs
`docs/VMS_DEVELOPMENT_PLAN.md`, `docs/TRIP_IMPLEMENTATION_GUIDE.md`, `docs/TRIP_SYSTEM_FINAL.md`, `docs/TRIP_DYNAMIC_FIELDS_GUIDE.md`, `docs/RECURRING_TRIPS_SIMPLE.md`, `docs/MIGRATION_CONSOLIDATION.md`, `docs/FRONTEND_UPDATES.md` are historical design/planning notes written at different stages of the project. They're useful for *why* a feature exists but several describe designs (e.g. weekly recurrence patterns, `TripService` classes, tables like `trip_recurring_series`/`trip_series_occurrences`) that were later simplified or never actually implemented. Treat `database/migrations/` and the current models as the source of truth over these docs, and verify anything you read there against the actual code before relying on it. (`docs/` also holds a few other planning notes not listed individually here — `ATTENDANCE_SYSTEM_PLAN.md`, `GOOGLE_GEOCODING_IMPLEMENTATION.md`, `PROJECT_IMPROVEMENTS.md`, `LARAVEL13_INERTIA3_UPGRADE_PLAN.md` — same caveat applies.)

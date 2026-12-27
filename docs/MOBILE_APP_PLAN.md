# VEMS Mobile App: Plan (MVP)

Status: **MVP built, not yet piloted.** The mobile API (2026-12-20) and the Expo app in `mobile/` (2026-12-27) cover the driver, employee and approver flows in §4: trips, start and complete, passenger check-in / check-out / no-show with an offline retry queue (tested in airplane mode), the attendance card, trip requests, the vehicle map, complaints, the notifications inbox and approvals. Push notifications are coded but wait on a one-time setup (package name, Expo account, Firebase, a development build; see `mobile/README.md`). The vehicle GPS tracking backend and web map from §4A are built (November 2026). What is left is listed under §4 and in §12, §14 and §15. Last checked against the code: 2026-12-27.

This document describes **what** the app does: scope, API, business rules and open questions. **How** to build it (tools, setup, folder layout, order of work) is in [MOBILE_APP_DEVELOPMENT.md](MOBILE_APP_DEVELOPMENT.md).

Related docs: [ROLES.md](ROLES.md), [USER_MANUAL.md](USER_MANUAL.md), [DEPLOYMENT.md](DEPLOYMENT.md), [UAT_CHECKLIST.md](UAT_CHECKLIST.md).

---

## 1. Goals

- Let **drivers** see their assigned trips and passenger lists, start and complete trips, and check passengers in and out from a phone.
- Let **employees** request trips, and see their own trips and trip history.
- Let **approvers** (department heads, transport managers) approve or reject pending trips from a phone.
- Reuse existing business rules. The mobile app is a new client for the same Laravel backend, not a second system.

### Non-goals (v1)

- Offline-first operation (only a simple retry queue for check-in/out, see §8).
- Editing trips, and creating or editing vehicles, users, routes, or stops. (Employees **can** request a new trip, decided 2026-12-20, see §4.2.)
- Reports, exports, document uploads, complaints with photos.
- iOS release (Android first; iOS can follow from the same codebase).

---

## 2. Decisions

| Topic | Decision | Reason |
|---|---|---|
| App count | **One app** with role-based screens | One codebase, one login, one store listing. |
| Framework | **React Native with Expo** (TypeScript) | Team already uses React 19 + TypeScript. Expo covers builds, OTA updates, push. |
| Platform order | **Android first**, iOS later | Lower cost to ship and test. |
| API style | **JSON API under `/api/v1`**, separate from Inertia web routes | Current app returns `Inertia::render()` only; mobile needs JSON. |
| Auth | **Laravel Sanctum personal access tokens** | Standard for Laravel mobile clients. Web session auth stays unchanged. |
| Authorization | Reuse **`spatie/laravel-permission`** and existing model scopes | One access model. Never trust the client to hide data. |
| Push | **Expo Push** (or FCM) triggered from the existing `TripNotifier` | Events already exist. |

### Current state of the repo (verified 2026-12-27)

- `laravel/sanctum` is installed (December 2026). Tokens last `SANCTUM_EXPIRATION` minutes (30 days by default) and are pruned nightly.
- `routes/api.php` serves `/api/v1`: every endpoint in §6.2 except the three marked "not built". The older `/api/stops` and `/api/geocoding/search` routes in `routes/web.php` are session helpers for the web pages.
- The Expo app is in `mobile/` (Expo SDK 58, Expo Router, TanStack Query). How it is built and run: [MOBILE_APP_DEVELOPMENT.md](MOBILE_APP_DEVELOPMENT.md) and `mobile/README.md`.
- Trip visibility already exists in `Trip::scopeVisibleTo()`.
- Passenger check-in/out already exists in `PassengerAttendanceService` (called by `TripPassengerController`). Check-in opens only once the trip is `in_progress`, and GPS (`latitude`, `longitude`) is required.
- **Passengers can check themselves in and out** of a trip they are on, while it is in progress (`capture-own-trip-attendance`, granted to `employee`). Drivers check in any passenger on their own vehicle's trip (`capture-passenger-attendance`).
- **Attendance follows the trips** (changed December 2026, `App\Services\TripDayAttendance`). Boarding a trip of a counted type (`training`, `inspection`, `complaints`, `incident inspection`) opens the passenger's day. Getting off the last counted trip closes it. The separate office check-in is gone: `AttendanceController::checkIn()` now only returns a message. Check-out, break start and break end are in `AttendanceService` (web and API), with GPS required. [ATTENDANCE_SYSTEM_PLAN.md](ATTENDANCE_SYSTEM_PLAN.md) still says "not yet implemented" and describes the older design, so treat it as out of date.
- **Idempotency keys are already stored** for passenger events (`TripPassenger::createPassengerEvent()`) and attendance events (`AttendanceRecord::findByIdempotencyKey()`). See §8 for what is still missing.
- **A trip can't start while its vehicle is on another trip that is in progress** (`Trip::vehicleBusyWith()`, checked in `TripStateService::start()`).
- **Complaints already exist** on the web: `trip_feedback` table, `TripFeedbackController` (create, list, show) and `TripFeedbackStateController` (assign, resolve, close, reopen). Employees already have `create-complaints` and `view-own-complaints`. Filing, listing and viewing go through `ComplaintService`, which the web and the API both use.
- **Vehicle GPS tracking is built** (§4A): positions are polled from the NITS vendor API, stored in `vehicle_locations`, shown on a web fleet map, and shown to people on a trip through `GET /trips/{trip}/vehicle-location`.

---

## 3. Users and roles

The app is one codebase. The screens shown depend on the permissions returned by the API.

| User | Typical role | Mobile screens |
|---|---|---|
| Driver | `driver` (user_type `driver`) | Today's trips, trip detail, passenger list, check-in/out, start/complete trip, trip history (own) |
| Employee / passenger | `employee` | My trips, trip detail, trip history, trip status |
| Department head | `department-head` + `approve-department-trips` | Pending approvals for their departments, approve/reject |
| Transport manager / admin | `transport-manager`, `admin` | Pending approvals, all trips (read), attendance correction (optional, v2) |

Screens are shown from the `permissions` array returned by `GET /api/v1/auth/me`. The server still checks every request.

---

## 4. MVP scope

**Built in the app (2026-12-27):** everything in §4.1–4.4 below, except:

- **Push notifications** (§4.1.10, §4.2.10, §4.3.3): the code is in the app, but pushes need the one-time setup in `mobile/README.md` and a development build, and have not been tested on a phone yet.
- **Driver's phone number** (§4.2.3): the app shows the driver's name only, until §14.2 is answered.
- **Attendance history** (§4.2.8): the API is built (`GET /attendance/history`); the app has no screen for it yet. Trip history is the Trips tab's past list.
- **Day check-out** (§4.2.6): the app's "End day" sends no factory or free-text location (both optional on the server).
- **Next stop and ETA** (§4.1.9, §4.2.7): not built on the web or in the app.
- **Complaints** (§4.3A): no safety notice (no emergency contact has been given), and no notification to the submitter when the status changes.
- **App version check** (§4.4): the app sends `X-App-Version`, but the server does not check it yet.

### 4.1 Driver

1. Log in; stay logged in on the device.
2. **Today's trips** (assigned to the driver's vehicle, scheduled for today).
3. **Trip detail**: trip number, date, route, vehicle, status, passenger list with per-passenger status.
4. **Check in** a passenger (GPS required, stop optional). Only once the trip has started.
5. **Check out** a passenger.
6. **Mark no-show**.
7. **Start trip** and **complete trip** (only through the model methods, see §6.3). Starting is refused while the vehicle is still on another trip.
8. **Trip history** for the driver's own trips.
9. **Live map of the vehicle on the trip:** last position and the route's stops, from the existing tracking endpoint (§4A.7). Next stop and ETA are not built yet.
10. Push notification when a trip is assigned or changed.

Not in v1: sending the vehicle's GPS from the driver's phone (§4A.9). Vehicles with a NITS tracker need no driver action. Revisit only if some vehicles have no tracker.

### 4.2 Employee

1. Log in.
2. **My trips**: upcoming and past, with status.
3. **Trip detail**: pickup, drop, time, vehicle (once assigned), driver name and phone (if the business agrees).
4. **Check in and check out of my trip** (one button each), while the trip is in progress. This is the same passenger check-in the driver does, on the employee's own row (`capture-own-trip-attendance`). GPS is required.
5. **Today's attendance card**: current status (not checked in / checked in / on break / checked out), check-in time, break time so far. On a counted trip type (§2), the trip check-in in step 4 is what opens the day. There is no separate attendance check-in button any more.
6. **Start break** and **end break**, and **check out** of the day with optional factory picker and free-text location, matching the web form. GPS is required.
7. **Track the vehicle:** map of the vehicle on their trip, with last position, speed when the tracker sends it, and the route's stops. Shown only while the trip is in progress (§4A.7). Next stop and ETA are not built yet.
8. **Trip history** and **attendance history** (own records, with break minutes and totals per day).
9. **Complaints and feedback** about their trips (§4.3A).
10. Push notification when a request is approved, rejected, or a vehicle is assigned.

11. **Request a trip** (decided 2026-12-20, §14.17): the same request the web form makes, without a vehicle (Logistics assigns one later). Validated with `StoreTripRequest` and saved through `TripCreator`, so the rules stay the same as the web form and the Excel import. The approvers and department head are notified through `TripNotifier::requested()`. Recurring requests (a date range, `StoreRecurringTripRequest`) can follow later.

**Who sees the attendance card:** the web dashboard passes `attendanceMode()` to the page, but the server no longer uses it to block any attendance action. Decide in §14 whether biometric users should see break and check-out at all, and if not, add a server-side check (§6.4).

### 4.3 Approver

1. **Pending approvals** (for their departments, or all if they have `approve-trips`).
2. Approve or reject with an optional reason.
3. Push notification when a new request needs approval.

### 4.3A Employee complaints and feedback

Employees can report a problem with a trip, or give feedback, from the phone. The web app already does this; the mobile app calls the same controller logic.

**Who can file:** any user with `create-complaints` (employees, and others as the roles allow), for a trip they **requested, rode on, or drove**. This is the same rule as `TripFeedbackController::store()` (`scopeTripsToUser()`). The app shows only trips that pass this check.

**Form fields** (from `TripFeedbackController::store()` validation):

| Field | Rule |
|---|---|
| Trip | required; picked from the user's own trips (recent, for example the last 60 days) |
| Type | `complaint` or `feedback` |
| Category | `driver_behavior`, `vehicle_condition`, `punctuality`, `safety`, `route`, `other` |
| Subject | required, up to 255 characters |
| Description | required |
| Driver rating | optional, 1–5 |
| Vehicle rating | optional, 1–5 |
| Anonymous | optional, default off |

- **Priority is not shown to employees.** The web form accepts it, but the default `low` is safer for the app, and staff set priority during triage. Confirm in §14.
- **Safety:** when the employee picks `safety`, show a short notice with the emergency contact the company wants used (to be provided, not invented). The complaint is still filed.
- **After submit:** the complaint cannot be edited (the web app has no edit route either). Only staff with `delete-complaints` can delete.
- **My complaints:** the list shows the employee's own complaints (`view-own-complaints`) with status `open`, `in_review`, `resolved`, or `closed`, and shows resolution notes once resolved.
- **Anonymity:** the web hides the submitter's name from other viewers (`TripFeedback::hideAnonymousSubmitterFrom()`), but `submitted_by` is still stored. The app must not say "fully anonymous" until management confirms what is hidden and from whom (§14).
- **Notifications:** today the web sends a notification only when a complaint is submitted (`TripNotifier::complaintSubmitted()`). There is no notification to the submitter when the status changes. Add one in phase C1 so employees know when their complaint is handled.
- **Photos:** not in the current table. Attachments, if wanted, go on the private disk through `PrivateDocument`. Phase 2 at the earliest.

### 4.4 Shared

- Login, logout, "me" (profile and permissions).
- **Server address:** built into release builds (`https://vems.rsc-bd.org`, set in `mobile/eas.json`), so users go straight to the login screen. The login screen shows the server, and **Change** saves another one on the phone after checking it with `GET /ping` (https only in release builds). Moving VEMS to another machine needs only a DNS change; a new domain needs a new build or update.
- Clear error messages for 401, 403, 404, 422, and network errors.
- App version check (force update when the API version is too old).

---

## 4A. Live GPS tracking of vehicles

### 4A.1 Goal

Transport managers and logistics staff see where each vehicle is now, and where it has been during the trip. Employees on a trip see where their vehicle is relative to their pickup. The system raises alerts when a vehicle is late, stopped too long, off route, or silent (no position received).

### 4A.2 Current state of the repo (verified 2026-12-20)

**Built (November 2026):**

| Part | Where |
|---|---|
| Tracker ID per vehicle | `vehicles.tracker_device_number` (unique, nullable) |
| Position history | `vehicle_locations` table, as drafted in §4A.4 |
| Current position snapshot | `vehicles.last_latitude`, `last_longitude`, `last_location_at`, `last_speed_kmh` |
| Vendor account per zone | `zones.nits_user_name`, `zones.nits_api_url`. Zones without one fall back to `NITS_USER_NAME` / `NITS_BASE_URL` in `.env` |
| Vendor client and field mapping | `app/Services/VehicleTracking/NitsClient.php`, `NitsPointMapper.php`, settings in `config/services.php` (`nits`) |
| Ingest rules | `VehicleLocationRecorder` (dedupe, future and speed checks, snapshot only moves forward) |
| Polling | `vems:poll-vehicle-locations`, every minute, fetching the last 15 minutes per vehicle |
| Web fleet map | `/vehicles-tracking` page (`vehicles/tracking.tsx`), JSON from `/vehicles-locations` and `/vehicles-locations/{vehicle}/trail` (last 60 minutes at most), permission `view-vehicle-tracking` |
| Trip vehicle for passengers and driver | `GET /trips/{trip}/vehicle-location` (`TripVehicleLocationController`, rules in `TripVehicleLocationService`), permission `track-trip-vehicle`, returns last position, `is_stale` (older than 10 minutes) and the route's stops |

**Not built:**

- Phone GPS sending (source A, §4A.9), the `send-vehicle-location` permission, and a phone ingest endpoint.
- Alerts (§4A.8): silent vehicle, stopped too long, off route, late to pickup.
- Next stop and ETA for passengers.
- Realtime push of positions (no Reverb or Pusher). Viewers poll.
- Retention clean-up of old `vehicle_locations` rows (§4A.11).

These are web (session) routes. The trip vehicle location also has an `/api/v1` version (`GET /api/v1/trips/{trip}/vehicle-location`, same service), which the app's map uses (built 2026-12-27: a small map on the trip and a full-screen map, polling every 15 seconds). The fleet map and trails have no `/api/v1` version: managers use the web map.

### 4A.3 Source of position: decide first

| Option | How it works | Pros | Cons |
|---|---|---|---|
| **A. Driver's phone (recommended for v1)** | The Expo app sends GPS from the driver's phone while a trip is in progress | No hardware cost. Uses the same app and login. Fast to build. | Depends on the phone being on, charged, with data, and the app allowed to run in the background. Android needs a foreground service and a Play Store justification for background location. |
| **B. Hardware GPS tracker (telematics box)** | A device fitted in the vehicle sends to the vendor, which forwards to a VEMS webhook | Works without a phone. Harder to tamper with or switch off. Usually has ignition and fuel data. | Hardware and monthly fees per vehicle. Vendor integration work. Installation. |
| **C. Existing vendor API (NITS) (recommended where a tracker is fitted)** | The VEMS backend polls the NITS API on a schedule for each vehicle's `device_number` and stores the points | Trackers already installed and paid for. No driver action needed. Works even if the phone is off. No new hardware. | Depends on the vendor's uptime, update rate and data quality, which are not yet confirmed (§4A.13). |

All three should feed **the same table** (`vehicle_locations`). Use **C** for vehicles that already have a tracker. Use **A** as a fallback for vehicles without one. B is only needed if the company wants new hardware.

**Decision (built):** C is in use. A is not built and is only needed if some vehicles have no tracker (§14).

### 4A.4 Data model (built as drafted)

**`vehicle_locations`** (append-only, one row per received point)

```
id                      bigint PK
vehicle_id              FK vehicles, indexed
trip_id                 FK trips, nullable (the trip active when the point was taken)
recorded_at             datetime (from the device clock, validated against server time)
received_at             datetime (server time)
latitude                decimal(10,7)
longitude               decimal(10,7)
accuracy_meters         decimal(8,2), nullable
speed_kmh               decimal(6,2), nullable
heading_degrees         smallint, nullable
source                  enum: 'vendor_api', 'phone', 'device'
device_id               string, nullable (phone ID, or vendor device number)
idempotency_key         string, unique per vehicle
index (vehicle_id, recorded_at)
```

**`vehicles`** (add a snapshot for fast list views, updated on each accepted point)

```
last_latitude, last_longitude, last_location_at, last_speed_kmh
tracker_device_number   string, nullable, unique (the NITS device_number for this vehicle)
```

Volume: one point every 10–30 seconds per moving vehicle. Example: 50 vehicles × 10 hours × 4 points per minute is about 120,000 rows a day. Keep raw points for a fixed period (for example 90 days, to be decided), then delete or archive them. Keep trip-level summaries (distance, stops, max speed) if reports need them after that.

### 4A.5 Ingest rules (the server must enforce these)

**Built for vendor points** in `VehicleLocationRecorder`: duplicate keys are ignored, points more than 120 seconds in the future are rejected, an implied speed over 150 km/h is rejected, and `vehicles.last_*` only moves forward in time. The batch endpoint, the driver permission check and the accuracy limit below are for phone points (source A), which are not built.

- Accept points in **batches** (array of up to 100 points per request), because phones buffer points when the signal drops.
- Only the **assigned driver** (`vehicles.driver_id`) or a user with `send-vehicle-location` for that vehicle may send points. Same pattern as attendance (`authorizeAttendanceAction`).
- Reject or flag points where:
  - `accuracy_meters` is above a threshold (for example 50 m).
  - `recorded_at` is more than a few minutes off server time, or in the future.
  - the implied speed from the previous point is physically impossible (for example over 150 km/h).
- Each point has an `idempotency_key`. A repeated key is accepted and ignored, which makes the retry queue safe.
- Update `vehicles.last_*` only if the point is newer than the current one. Out-of-order points still get stored, but do not move the "current position".
- Return per-point results (`accepted`, `duplicate`, `rejected` with reason) so the app can clear its queue correctly.
- **Vendor points** (source C) are not pushed by a phone. A scheduled job calls the vendor API per vehicle with a `tracker_device_number` and writes the points through the same validation. The dedupe key is the vendor device number plus the vendor timestamp, since the vendor gives no idempotency key.

### 4A.6 Realtime delivery to viewers

| Option | Effort | Latency | Notes |
|---|---|---|---|
| **Polling** every 10–15 s (recommended for v1) | Low | 10–15 s | Uses the existing JSON endpoints. Works on web and mobile without new infrastructure. |
| **Laravel Reverb** (WebSockets) with private channels | Medium | About 1 s | Needs a process to keep running on the server (add it to `composer dev` and to the deployment docs). Channels authorized by permission. |

Start with polling. Move to Reverb when the map page is in daily use and the 10–15 s delay is a complaint. The ingest code should dispatch a `VehicleLocationUpdated` event either way, so switching later is a small change.

**Current state:** polling is built. No `VehicleLocationUpdated` event is dispatched yet. Positions are no fresher than the vendor poll (every minute), so polling the API more often than every 15–30 seconds from the app gains nothing.

### 4A.7 Who sees what

| Viewer | Sees | Permission |
|---|---|---|
| Transport manager, admin, super-admin | All vehicles, live map, trails | `view-vehicle-tracking` |
| Management | Live map, read-only | `view-vehicle-tracking` |
| Employee on a trip | Vehicle on their trip: last position, speed (if sent), route stops. Next stop and ETA later | `track-trip-vehicle` + a passenger on the trip |
| Driver | Vehicle they drive: same map as employees | `track-trip-vehicle` (plus `send-vehicle-location` only if phone sending is built) |

Logistics is not a separate role: `assign-vehicles` belongs to `transport-manager`, which already has `view-vehicle-tracking`.

**Only their own started trip (decided 2026-12-27):** a trip's passengers and its vehicle's driver see the position only while the trip is `in_progress`. The requester (when not riding) and staff who can see every trip do not; staff use the fleet map (`view-vehicle-tracking`). This replaced the earlier 30-minute window before the scheduled start. The rule is in `TripVehicleLocationService` (web and app); `mayTrack()` fills the app's `actions.can_track_vehicle`. Otherwise the endpoint returns `available: false` with a reason (`not_on_trip`, `no_vehicle`, `not_started`, `trip_closed`, `no_position`).

**Employees and drivers do not see the trail.** They see the current position and the trip's route and stops only. Trails stay with users who have `view-vehicle-tracking`. This is the main privacy limit in this design.

`view-vehicle-tracking` and `track-trip-vehicle` are in `RolePermissionSeeder` (`track-trip-vehicle` granted to `employee` and `driver`). `send-vehicle-location` is not, because phone sending is not built.

Permissions are added in `RolePermissionSeeder` only, then deployed with `php artisan permissions:update` (add-only). No migration for permissions, per project rule.

### 4A.8 Alerts (not built)

Use the existing `TripNotifier` and `AlertNotification`, and the scheduled `vems:trips-needing-attention` job:

- **Silent vehicle:** no accepted point for N minutes (for example 10) while a trip is in progress.
- **Stopped too long:** speed near zero for N minutes away from a planned stop.
- **Off route:** position farther than X metres from the planned route for more than Y minutes.
- **Late to pickup:** estimated arrival at the next stop is later than the scheduled pickup time (estimate from distance and recent average speed; v2 unless a routing API is added).
- **Arrived at stop:** optional, used for auto-marking stops in the trip.

Recipients are the transport managers for the vehicle's zone, through `NotificationRecipients::withPermission()`.

### 4A.9 Driver phone behaviour (fallback, for vehicles without a tracker; not built, not in v1)

- Start sending when the trip is set to `in_progress` (`startTrip()`) and stop when it completes or is cancelled.
- Foreground: every 10 seconds while moving, every 60 seconds while stopped. Background: a foreground service on Android with a visible notification ("Sending vehicle location"). iOS later.
- Ask for location permission with a clear explanation before the first trip.
- Store points in the local queue when offline and send in batches when the signal returns. Show a "Location: last sent 3 min ago" line on the driver screen so the driver knows when it is not working.
- Use the phone's fused location (Expo Location). Check the battery impact on a real phone during the pilot.
- If the driver turns location off, the app must say so clearly. Silent vehicle alerts (§4A.8) cover this case.

### 4A.10 Web map (built)

The live map page on the web app is built: `/vehicles-tracking`, Leaflet, a marker for each vehicle with a position, a trail for the last hour, and search plus zone and status filters. Trip pages have a Track button that shows the trip's vehicle. The mobile app's map screen should use the same data (through `/api/v1`), not a second implementation.

### 4A.11 Privacy, policy and retention

- Vehicle position is linked to the driver, so it is personal data. Tell drivers what is collected, why, how long it is kept, and who can see it, and get it into the company policy before the pilot.
- Retention period is a business decision (§14). Delete old raw points on a schedule, and log who viewed a driver's trail.
- Employees see only their own trip's vehicle, and only during the trip (§4A.7).
- Do not use tracking data for performance scoring without a written decision from management.

### 4A.12 Cost and infrastructure notes

- Map tiles: the web map uses OpenStreetMap tiles, which are free but have usage policy limits. The mobile app's map is built with `react-native-maps`, which uses Google Maps on Android. It works in Expo Go and development builds, but a store build needs a Google Maps API key (free up to a usage limit, then billed). Confirm in §14.12.
- Storage: the volume in §4A.4 is manageable in MySQL with the index above. Partition or archive if the table grows past what backups handle comfortably (see `docs/DEPLOYMENT.md` backups).
- Queue: the ingest should be fast (a single insert or a small batch), with alerts dispatched to the queue so they do not slow requests.
- Hardware option (§4A.3 B) adds vendor fees per vehicle.

### 4A.13 Vendor API: NITS (integrated)

**How it works now:**

- Endpoint: `https://atom.nits.com.bd:8080/ntrack/nits_api/rscbd.php` (default `NITS_BASE_URL`). Each zone can have its own account and URL (`zones.nits_user_name`, `zones.nits_api_url`), because the vendor only returns devices that belong to the account.
- Parameters: `user_name` (the vendor account), `device_number` (the tracker ID), `date`, `s_time`, `e_time` (a time window on that date).
- Response: HTTP 200 with a `text/html` content type, containing JSON. Records are under `device_details`.
- **Record fields confirmed from a live response:** `date`, `time`, `lat`, `lng`. **No speed and no heading.** Field names, timezone (`Asia/Dhaka` by default) and speed unit are set in `config/services.php` (`nits`) through `NITS_*` variables, so they can change without a code change.
- `vems:poll-vehicle-locations` runs every minute and asks for the last 15 minutes per vehicle with a `tracker_device_number`. Repeated points are dropped by the dedupe key (device number plus vendor time).
- Polling does nothing when no account is configured. A vehicle whose zone has no account is skipped and logged.
- Logs show only the last 4 digits of a device number, and never the full URL.
- The vendor is called from the **backend only**. Apps read positions from VEMS, so the vendor account and URL never reach the phone.

**Still open with NITS:**

1. Update interval for each device, and the typical delay before a position appears in the API.
2. Is there a "latest position" call? What is the rate limit? (The every-minute poll with one call per vehicle must stay within it as vehicles are added.)
3. Can speed and heading be added to the response? Without speed, `last_speed_kmh` stays empty and the "stopped too long" alert (§4A.8) must be worked out from positions.
4. What does "No Record Found" mean: no movement, or tracker offline? Today VEMS stores nothing and the position turns stale after 10 minutes.
5. Uptime, support contact, and any cost per device or per call.
6. Terms: can VEMS store positions for the retention period in §4A.11, and can the data be shown to employees for their trip?
7. Credentials: can each zone have a dedicated VEMS account rather than the shared `rscbd` user?

## 5. Architecture

```
┌──────────────────────┐        HTTPS + Bearer token        ┌──────────────────────────┐
│ Expo app (one app)   │ ─────────────────────────────────▶ │ Laravel (existing)        │
│ - screens by role    │ ◀───────────────────────────────── │ routes/api.php  /api/v1   │
│ - secure token store │          JSON                      │ Sanctum auth              │
│ - retry queue        │                                    │ Controllers → Models      │
└──────────┬───────────┘                                    │ TripNotifier              │
           │ push token                                     └────────────┬─────────────┘
           ▼                                                              │ push
   Expo Push / FCM  ◀─────────────────────────────────────────────────────┘
```

### Backend changes

- `php artisan install:api` (installs Sanctum, the `personal_access_tokens` migration and `routes/api.php`).
- `routes/api.php` with a `v1` prefix and `auth:sanctum` middleware.
- Add `app/Http/Controllers/Api/V1/` controllers. Each one is thin: validate, check permission, call the same model methods the web controllers call, return a Resource.
- Add API Resources (`app/Http/Resources/Api/V1/`) so responses have stable shapes independent of Inertia props.
- Business logic that sat in web controllers now lives in shared services (`TripStateService`, `PassengerAttendanceService`, `TripVehicleLocationService`). API controllers call these services. Do not copy their rules into the API controllers. Step-by-step: [MOBILE_APP_DEVELOPMENT.md](MOBILE_APP_DEVELOPMENT.md) §6.4.
- Add a `device_tokens` table (user_id, token, platform, last_seen_at) for push.

### Mobile app structure (built; details in MOBILE_APP_DEVELOPMENT.md §7.2)

```
mobile/src/
  app/                   # Expo Router screens (file-based routes)
    sign-in.tsx
    (tabs)/              # Home, Trips, Complaints, Notifications, Profile (shown by permission)
    trips/[id].tsx       # trip detail, Start / Complete, passengers, Approve / Reject
    trips/[id]/map.tsx   # vehicle map
    trips/new.tsx        # trip request form
    complaints/new.tsx, complaints/[id].tsx
    approvals.tsx        # all pending approvals (Home shows the first 3)
  api/                   # fetch client (token, 401 handling), endpoints, hand-written types
  auth/                  # token in expo-secure-store, user and permissions
  queue/                 # offline retry queue for passenger actions (expo-sqlite kv-store)
  push/                  # expo-notifications: permission, token registration, taps
```

Android shows at most five tabs, so approvals are a Home section with a "See all" screen, not a tab. Types mirror the API Resources, the same way `resources/js/types/` mirrors backend models.

---

## 6. API design

### 6.1 Conventions

- Base URL: `https://<host>/api/v1`
- Auth: `Authorization: Bearer <token>`
- Content type: `application/json`
- Dates: ISO 8601 in `Asia/Dhaka` (`config('app.timezone')`).
- Errors: `{ "message": "...", "errors": { "field": ["..."] } }` (Laravel default for 422).
- Lists are paginated: `?page=`, `?per_page=` (max 50). Response includes `meta` and `links`.
- Passenger and attendance writes accept an optional `idempotency_key` (see §8). Trip start and complete do not.
- Each mobile request sends `X-App-Version` so the server can refuse very old clients. The app sends it; the server does not check it yet.

### 6.2 Endpoints

| Method | Path | Purpose | Permission (server-side) | Maps to existing |
|---|---|---|---|---|
| GET | `/ping` | `{"app":"vems","api":"v1"}`, so the app can check a server address before saving it | none (rate-limited) | `PingController` |
| POST | `/auth/login` | Username or email + password → token (active users only) | none (rate-limited) | `Auth\LoginRequest` logic |
| POST | `/auth/logout` | Revoke current token | auth | new |
| GET | `/auth/me` | User, roles, permissions | auth | `HandleInertiaRequests` shape |
| POST | `/devices` | Register or refresh the phone's Expo push token (`token`, `platform` android\|ios, `device_name`); tied to the current login | auth | `DeviceController` |
| DELETE | `/devices` | Stop pushes to this phone (`token`) | auth | `DeviceController` |
| GET | `/notifications` | In-app notifications, newest first, `?unread=1`, `meta.unread_count`; ids for the app in `payload` | `view-notifications` | `NotificationController` (same rows as the web bell) |
| POST | `/notifications/{id}/read`, `/notifications/read-all` | Mark read | `view-notifications` | same |
| GET | `/trips` | Trip list, filters: `date`, `status`, `scope=today\|upcoming\|history` | `view-trips` or `view-own-trips` | `TripController@index`, `Trip::scopeVisibleTo()` |
| GET | `/trips/{trip}` | Trip detail with passengers and their status | same as above, plus `Trip::scopeVisibleTo()` | `TripController@show` |
| GET | `/trips/options` | Choices for the request form: trip types (with `counts_attendance`), priorities, departments, `default_department_id`, routes with stops, factories, logistics, user groups with members; vehicles only with `assign-vehicles` (`can_assign_vehicle`) | `create-trips` | `Api\V1\TripOptionsController@index` (same lists as `TripController@create`) |
| GET | `/trips/options/passengers?search=&limit=` | Active employees by name or employee ID, max 50 (no full staff list) | `create-trips` | `Api\V1\TripOptionsController@passengers` |
| POST | `/trips` | Request one trip on one date (no vehicle unless the user assigns vehicles); `is_recurring` must be false or left out. Returns 201 with the trip detail | `create-trips` | `Api\V1\StoreTripRequest` (web rules minus recurring) + `TripCreator::create()` + `TripNotifier::requested()` |
| POST | `/trips/{trip}/start` | Start trip | `edit-trips`, or driver of the vehicle with `check-in-trips` | `TripStateService::start()` |
| POST | `/trips/{trip}/complete` | Complete trip | `edit-trips`, or driver of the vehicle with `check-out-trips` | `TripStateService::complete()` |
| POST | `/trips/{trip}/passengers/{tp}/check-in` | Check in (GPS required, trip must be in progress) | `capture-passenger-attendance` + driver/`edit-trips`, or the passenger on their own row with `capture-own-trip-attendance` | `PassengerAttendanceService::checkIn()` |
| POST | `/trips/{trip}/passengers/{tp}/check-out` | Check out | same as check-in | `PassengerAttendanceService::checkOut()` |
| POST | `/trips/{trip}/passengers/{tp}/no-show` | Mark no-show | `capture-passenger-attendance` + driver/`edit-trips` | `PassengerAttendanceService::markNoShow()` |
| GET | `/trips/{trip}/passenger-events` | Event history for one trip. **Not built:** the trip detail already carries each passenger's status and times | `view-trips` or driver of the trip | `TripController@passengerEvents` (filtered) |
| GET | `/approvals` | Pending trips the user may decide on (all with `approve-trips`, a head's own departments otherwise), soonest first, with `requester` | `approve-trips`, `reject-trips` or `approve-department-trips` | `Trip::scopeAwaitingDecisionBy()` |
| POST | `/trips/{trip}/approve` | Approve; returns the trip detail. `actions.can_approve` / `can_reject` on the detail say whether to show the buttons | `approve-trips` or department head | `TripStateService::approve()` |
| POST | `/trips/{trip}/reject` | Reject with reason | `reject-trips` or department head | `TripStateService::reject()` |
| GET | `/attendance/today` | Today's day (null before it opens) with events and the trip that opened it, `status`, `attendance_mode`, `actions` (`can_start_break`, `can_end_break`, `can_check_out`), and today's trip rows with `counts_attendance` | `capture-own-attendance` | `AttendanceService` (`todaysRecord`, `allowedActions`) + `TodayTripRows` |
| POST | `/attendance/break-start` | Start break (GPS required) | `capture-own-attendance` | `AttendanceService::startBreak()` |
| POST | `/attendance/break-end` | End break (GPS required) | `capture-own-attendance` | `AttendanceService::endBreak()` |
| POST | `/attendance/check-out` | Check out of the day (GPS required), optional `factory_id` / `location_name` | `capture-own-attendance` | `AttendanceService::checkOut()` (also checks the user out of trips still running) |
| GET | `/attendance/history` | Own attendance days, newest first, paginated (`per_page` ≤ 50), `from` / `to` dates | `capture-own-attendance` | `AttendanceService::historyQuery()` |
| GET | `/trips/{trip}/vehicle-location` | Vehicle's last position, `is_stale`, route stops; only while the user is on the trip and it is in progress (§4A.7) | `track-trip-vehicle` + trip visible to user (`Trip::scopeVisibleTo()`) | `TripVehicleLocationService::forUser()` (the web route returns the same JSON) |
| GET | `/vehicles/live` | Vehicles with last position, for a manager map. **Not built** (only if managers get the map in the app) | `view-vehicle-tracking` | `VehicleLocationController@index` |
| GET | `/vehicles/{vehicle}/trail?minutes=` | Points for the last N minutes (max 60). **Not built**, same reason | `view-vehicle-tracking` | `VehicleLocationController@trail` |
| GET | `/complaints/options` | Types, categories, and the user's trips from the last 60 days up to today that they may file about (max 100) | `create-complaints` | `ComplaintService::tripsFor()` |
| GET | `/complaints` | Own complaints (or all, with `view-complaints`; `?mine=1` for own only), newest first, `status[]`, `type`, `per_page` ≤ 50 | `view-own-complaints` / `view-complaints` | `TripFeedback::visibleTo()` |
| POST | `/complaints` | File complaint or feedback (§4.3A). `priority` is ignored (starts `low`). Returns 201 | `create-complaints`, trip in user's scope | `ComplaintService::submit()` |
| GET | `/complaints/{complaint}` | One complaint with status and resolution notes; `submitter` is null on an anonymous entry for anyone but the submitter | owner or `view-complaints` | `ComplaintService::mayView()` |

There is no `/attendance/check-in` endpoint: the day opens from a trip check-in (§2, §6.4).

Endpoints deliberately **not** in v1: update/delete trips, recurring trip requests, vehicle reassignment, correction of attendance events, user and vehicle admin, and phone GPS sending (`POST /vehicles/{vehicle}/locations`, §4A.9).

### 6.3 Business rules the API must keep

These already exist in the backend. The API must use them, not reimplement them.

- **Status lifecycle** (`App\Enums\TripStatus`): `pending → approved → assigned → in_progress → completed`. `rejected` and `cancelled` are terminal. Transitions are enforced by `Trip::canTransitionTo()` and `transitionTo()`.
- **Start/complete** go through `TripStateService::start()` and `complete()` (which call `startTrip()` and `completeTrip()`). Do not write `status` or `is_completed` directly, because `TripObserver` sets `start_time`/`end_time` and flips status together.
- A trip **cannot start without a vehicle**, and **cannot start while its vehicle is on another trip in progress** (`Trip::vehicleBusyWith()`).
- **Who may start/complete:** `edit-trips`, or the driver assigned to the trip's vehicle who also has `check-in-trips` (start) or `check-out-trips` (complete) (`TripStateService::authorizeStartOrComplete()`).
- **Check-in** opens only when the trip is `in_progress`, needs `latitude` and `longitude`, and is refused if the passenger is not `pending` or `no_show` (returns "already checked in").
- **Check-in/out** is refused if the trip does not accept attendance (`ensureTripAcceptsAttendance`).
- **Attendance authority**: user must have `edit-trips`, or be the driver assigned to the trip's vehicle (`authorizeAttendanceAction`). Permission alone is not enough. The one exception: a passenger with `capture-own-trip-attendance` may check themselves in and out on their own row while the trip is in progress (`authorizeCheckInOut`).
- **Counted trips open and close the day:** checking in on a trip of a counted type opens the passenger's attendance, and checking out of their last counted trip closes it (§6.4). The API gets this for free by calling the same model methods.
- **Passenger status values**: `pending`, `boarded`, `completed`, `no_show`.
- **Event types** stored in `trip_passenger_events`: `check_in`, `check_out`, `no_show`, plus corrections (`source = CORRECTION_SOURCE`). Events are append-only.
- Every passenger status change writes an event (the model handles this in `recordPassengerEvent`).
- **Trip visibility** (`Trip::scopeVisibleTo()`): users with `view-trips` see all trips. Others see trips where they are the requester, a passenger, the assigned driver, or (with `approve-department-trips`) a trip in a department they head.

---

### 6.4 Attendance rules the API must keep

Taken from the code (`App\Services\TripDayAttendance`, `AttendanceController`, `AttendanceRecord`). [ATTENDANCE_SYSTEM_PLAN.md](ATTENDANCE_SYSTEM_PLAN.md) describes an older design where employees checked in to the day separately. Use it for background only.

- **The day follows the trips** (`TripDayAttendance`):
  - Only trips whose `trip_type` is `training`, `inspection`, `complaints` or `incident inspection` count (`ATTENDANCE_TRIP_TYPES`). Other trips, including pick-up and drop-off, are boarding only.
  - Checking in on a counted trip opens the day (`boarded()`), unless the day is already open. One check-in per day.
  - Checking out of a counted trip closes the day (`dropped()`), unless the passenger is still on another counted trip in progress.
  - The source is `self_service` when the passenger checked themselves in, and `manual` when a driver or manager did it.
  - Completing a trip drops all passengers still boarded (`TripStateService::dropBoardedPassengers()`), which can close their day.
- **No separate check-in:** `AttendanceController::checkIn()` refuses with a message. The mobile app must not show an attendance check-in button.
- **State machine** for the rest (enforced by `AttendanceRecord` methods, never raw writes):
  - `startBreak()`: only from `checked_in`.
  - `endBreak()`: only from `on_break`.
  - `checkOut()`: from `checked_in` or `on_break`. If on a break, the open break is closed first and logged as a correction, never left open. A manual check-out also checks the passenger out of the matching trip (`resolveTripFanOut()`).
- **Idempotency:** every write takes a client-generated `idempotency_key`. A repeated key returns the original event. This is what makes the offline retry queue (§8) safe.
- **Mode gate:** `attendanceMode()` (department setting or user override, default `biometric`) is passed to the web page, but the server no longer uses it to refuse anything. Decide in §14 whether biometric users may use break and check-out. If not, add the check on the server for web and API together.
- **Location:** GPS is required on break and check-out, and shown, not enforced. A check-out outside the geofence is flagged (`flagIfOutsideGeofence`), not rejected.

## 7. Data shapes (draft)

**Built shapes (2026-12-20):** the real responses are defined by `app/Http/Resources/Api/V1/` (`TripResource`, `TripDetailResource` with `passengers` and `actions`, `TripPassengerResource`, `AttendanceDayResource`, `ComplaintResource`, `UserResource`) and shown in `tests/Feature/Api/V1/`. Lists and single trips are wrapped in `data` (lists add `links` and `meta`). Use those over the drafts below.

### Login response

```json
{
  "token": "1|abc...",
  "user": { "id": 12, "name": "Rahim", "employee_id": "E-0042", "user_type": "driver" },
  "roles": ["driver"],
  "permissions": ["view-own-trips", "capture-passenger-attendance"]
}
```

### Trip (list item)

```json
{
  "id": 318,
  "trip_number": "T-2026-0318",
  "scheduled_date": "2026-11-05",
  "start_time": "07:30",
  "status": "approved",
  "is_completed": false,
  "vehicle": { "id": 7, "registration_number": "DHAKA-METRO-LA-12-3456" },
  "route": { "id": 3, "name": "Uttara to Gulshan" },
  "passenger_count": 22
}
```

### Trip (detail) adds passengers

```json
{
  "passengers": [
    {
      "id": 901,
      "user": { "id": 55, "name": "Karim", "employee_id": "E-0101" },
      "status": "pending",
      "pickup_stop": { "id": 14, "name": "Uttara Sector 7" },
      "dropoff_stop": { "id": 2, "name": "Head Office" }
    }
  ]
}
```

Field names above are a draft. Confirm them against the actual columns in `trips`, `trip_passengers`, and `vehicles` before writing the Resources, since the existing `resources/js/types/trip.ts` is hand-written and may differ.

### Check-in request

```json
{
  "event_time": "2026-11-05T07:42:10+06:00",
  "stop_id": 14,
  "latitude": 23.8759,
  "longitude": 90.3795,
  "gps_accuracy_meters": 12,
  "area_name": "Uttara",
  "device_id": "android-7f3c...",
  "idempotency_key": "b1f0c2e8-..."
}
```

`latitude` and `longitude` are required. The other fields are optional, matching the web validation. The app should always send `idempotency_key`, and `event_time` set to the moment of the tap, so a queued check-in sent later keeps the real time.

---

## 8. Offline and retry behaviour

Drivers often have weak signal. v1 does **not** support full offline use, but it should:

1. Save each check-in/out/no-show locally with a generated `idempotency_key` (UUID) before sending.
2. Send it. On success, remove it from the queue.
3. On network failure, keep it in the queue and retry when the app is open or the network returns.
4. The server must treat a repeated `idempotency_key` as "already done" and return the original result. **Built (2026-12-20) for passenger check-in, check-out and no-show:** `PassengerAttendanceService` looks up the key before the status checks and returns the original event (HTTP 200, same `event.id`). Attendance events (`AttendanceRecord::findByIdempotencyKey()`) already did this. Trip start and complete have no key: a retried start gets "Trip cannot be started in current status.", which the app should treat as done when the trip is already `in_progress`.
5. Show a visible "pending sync" badge on passengers with queued actions.

**Built in the app (2026-12-27):** `mobile/src/queue/`. A queued action shows on the passenger's row with "Waiting for connection" or "Saving…", is sent in order when the network returns, when the app comes back to the front and every 30 seconds, and survives the app being closed. A refusal from the server (422, 403, 404) is dropped from the queue and shown with the server's message. Tested in airplane mode on the Android emulator on 2026-12-27 (details in [MOBILE_APP_DEVELOPMENT.md](MOBILE_APP_DEVELOPMENT.md) §7.5). Attendance card actions are sent online only, not queued.

---

## 9. Push notifications

| Event | Recipient | Source |
|---|---|---|
| Trip request needs approval (also after an Excel import) | approvers + department head | `TripNotifier::requested()`, `imported()` |
| Trip approved, no vehicle | Users with `assign-vehicles` (not mobile in v1) | `TripNotifier::needVehicles()` |
| Vehicle assigned / changed | requester, assigned driver | `TripNotifier::vehicleAssigned()` |
| Trip cancelled | requester, driver | `TripNotifier::cancelled()` |
| Request approved / rejected | requester | `TripStatusUpdated`, sent by `TripStateService::approve()`, `bulkApprove()`, `reject()` |
| Vehicle assigned, for passengers | passengers on the trip | **Not sent today** (only the requester is told). Decide in §14 |
| Complaint status changed | submitter | **Not sent today** (§4.3A) |

Implementation (built 2026-12-20):
- Every notification above is also pushed: `AlertNotification`, `TripStatusUpdated` and `ComplaintAssigned` send through `ExpoPushChannel` next to `database`, so recipients and zones stay exactly as for the bell. The push body is the bell message; its `data` carries `type` and ids such as `trip_id` or `complaint_id`.
- Tokens live in `device_tokens`, one per phone, tied to the login that registered them: logout, an expired login or a deactivated account removes them.
- Sending runs on the queue (`SendExpoPushNotifications`, batches of 100, 3 tries). A token Expo reports as `DeviceNotRegistered` is deleted. Push receipts are not checked yet.
- `PUSH_ENABLED=false` stops all pushes; `EXPO_ACCESS_TOKEN` is needed only with enhanced push security.
- The bell row and the push share the notification's id (`notification_id` in the push data), so tapping a push marks the same row read.

App side (coded 2026-12-27, `mobile/src/push/`): asks for permission once, registers the token with `POST /devices` on every start, shows pushes as banners while the app is open, refreshes the inbox and badge when one arrives, and on a tap marks it read and opens its trip or complaint. Profile shows whether pushes are on. Not working yet: Expo Go cannot receive pushes on Android, so this needs the one-time setup in `mobile/README.md` (package name, Expo project, Firebase and its FCM key, a development build) and `PUSH_ENABLED` with a queue worker on the server. Then test it on a phone.

---

## 10. Security

- Tokens: Sanctum personal access tokens with an expiry (for example 30 days), revocable per device. Store them with `expo-secure-store`, never in AsyncStorage.
- Login rate limit (`throttle:` middleware) on `/auth/login`.
- Every endpoint checks permission and model visibility on the server. Hiding a screen in the app is not access control.
- Passenger personal data (employee ID, name) shown only to users who can already see it on the web.
- No sensitive documents (NID, licence scans) in the API. Those stay on the private `DocumentController` routes.
- HTTPS only. Certificate pinning is optional for v1.
- Log API access for attendance writes (who checked whom in, from which device), since that data is operational evidence.
- Test the 403 cases: a driver must not check in passengers on another driver's vehicle.

---

## 11. Testing

- **Backend**: Pest feature tests under `tests/Feature/Api/V1/` for each endpoint: success, 401 without token, 403 without permission, 403 for a driver on a different vehicle, 422 validation, idempotent retry. The suite runs on in-memory SQLite (`phpunit.xml`).
- **Mobile**: unit tests for the API client and the retry queue (none yet: the app has lint and typecheck only); manual test script on Android (login, check-in on poor signal, airplane mode and back). The airplane-mode test of the retry queue was done by hand on the emulator on 2026-12-27.
- **UAT**: add a mobile section to `docs/UAT_CHECKLIST.md` with real drivers on real trips for one week before rollout.

---

## 12. Delivery plan

| Phase | Work | Output |
|---|---|---|
| 0. Decisions | Confirm role list, first audience (drivers), Android-only, hosting URL, store accounts | Signed-off scope |
| 1. Backend auth | **Done:** Sanctum, `routes/api.php`, login/me/logout, rate limit, device registration, tests | Token login works from Postman |
| 2. Backend trips | **Done (2026-12-20).** Trip list (`scope=today\|upcoming\|history`), detail with `actions`, start/complete, check-in/out/no-show with idempotency, trip vehicle position, tests | API complete for drivers |
| 3. Mobile skeleton | **Done (2026-12-20).** Expo project, login, secure storage, API client, role-based tabs. Runs in Expo Go; the development build waits on the push setup (phase 7) | Installable dev build |
| 4. Driver screens | **Done (2026-12-27).** Today's trips, trip detail, check-in/out queue (tested in airplane mode), start/complete, history | Driver flow works end-to-end |
| 5. Employee screens | **Done (2026-12-27).** My trips, detail, history, own check-in/out, attendance card, trip request. No attendance history screen yet | Employee flow |
| 6. Approvals | **Done (2026-12-27).** Backend (pending list, approve/reject, `can_approve` / `can_reject` flags) and the app: a Home section, a list of all pending trips, Approve and Reject on the trip | Approver flow |
| 7. Push | **Backend done (2026-12-20), app code done (2026-12-27).** Still to do: the one-time setup in `mobile/README.md`, a development build, and a test on phones | Push working on test devices |
| T0. Vendor integration (NITS) | **Done.** Client, per-zone accounts, `tracker_device_number`, poll every minute, mapping into `vehicle_locations`, masked logging. Rate limits still to confirm (§4A.13) | Live positions for vehicles with a tracker |
| T1. Tracking backend | **Done for vendor points.** `vehicle_locations`, `vehicles.last_*`, ingest rules, permissions in seeder. The phone ingest endpoint belongs to T3 | Points stored and deduplicated |
| T2. Web live map | **Done.** `/vehicles-tracking` with trails, search and filters (§4A.10) | Managers see live vehicles on the web |
| T3. Driver background sending (fallback) | **Not in v1.** Expo Location, foreground service (Android), offline batching (§4A.9), only for vehicles without a vendor tracker | Phone sends points during a real trip |
| T4. Alerts | Not started. Silent, stopped, off-route alerts via `TripNotifier` and scheduled command (§4A.8) | Alerts reach managers in pilot |
| T5. Employee and driver view | **Done on the web and in the app (2026-12-27):** the Track button on the web, and in the app a map on the trip, both only while the user's own trip is in progress (§4A.7). Next stop and ETA not built | Employees and drivers see their vehicle |
| T6. Realtime (optional) | Not started. Laravel Reverb and `VehicleLocationUpdated` broadcast (§4A.6) | Map updates in about 1 second |
| C1. Complaints | **Done in the app (2026-12-27):** file, list and detail (§4.3A). Still to do: the status-change notification to the submitter, and the safety notice once an emergency contact is given | Employees file and track complaints in the app |
| 8. Pilot | Internal Play track, 5–10 drivers, one week | Bug list, go/no-go |
| 9. Release | Play Store production, runbook, support contact | Live |

Rough effort for one developer with Laravel and React experience: phases 1–2 about 2 weeks (including moving shared logic out of the web controllers), phases 3–4 about 3 weeks, phases 5–7 about 3 weeks, pilot and release about 2 weeks. Treat these as estimates to refine after phase 0.

---

## 13. Store and operations

- **Distribution for now** (decided 2026-12-27): the `preview` APK only, installed directly from the EAS build link, with updates on the `preview` channel. Android package name `rsc.vems`. No Google Play or App Store yet; the points below apply when that changes.

- **Google Play**: one-time developer account fee. Needs a privacy policy URL (the app handles personal data and location), data-safety form, and a target SDK that meets current Play requirements at release time.
- **Apple App Store** (later): yearly developer fee, review guidelines for location and background use.
- **Hosting**: confirm the production URL and TLS certificate before phase 3. Follow `docs/DEPLOYMENT.md` for queue worker and scheduler, since push notifications run through the queue.
- **Updates**: Expo OTA (`expo-updates`, installed 2026-12-27) for JavaScript-only changes, published to the `preview` channel first, then `production`. The app downloads in the background and offers a restart; it never restarts by itself. Native changes need a new store build. Linked to the Expo project `@rscitbds-team/rsc-vems` (2026-12-27); builds from then on receive updates (`mobile/README.md`).
- **Support**: a named contact for drivers, and a simple way to report a bad check-in.

---

## 14. Open questions

1. Which users get the app first: drivers only, or drivers and approvers together?
2. Should employees see the driver's name and phone number?
3. **Resolved (by the code):** passengers check themselves in and out on the trip, while it is in progress (`capture-own-trip-attendance`), and that is also what opens their attendance day on a counted trip. Drivers still check in passengers from the trip screen. There is no separate attendance check-in.
4. **Resolved (by the code):** GPS is required for passenger check-in/out, break and day check-out.
5. **Answered by what was built:** v1 has the retry queue for passenger actions (§8), tested in airplane mode on 2026-12-27. Full offline use is not planned unless the pilot shows a need.
6. **Resolved (by the code):** both are used, for different things. `capture-passenger-attendance` (and `capture-own-trip-attendance` for one's own row) drives passenger check-in/out. `check-in-trips` / `check-out-trips` let the assigned driver start and complete the trip.
7. Who owns the production API host and the Play Console account?
8. Target Android versions and the mix of devices in use.
9. **Tracking source:** NITS (C) is built and in use. Still open: which vehicles have a tracker and a `tracker_device_number` entered, and whether vehicles without one need the phone fallback (A) or new hardware (B).
10. **Tracking retention:** how long are raw GPS points kept (no clean-up runs today), and who may view a driver's trail?
11. **Who sees live positions:** built as transport managers, management and admins (all vehicles), and employees and drivers (their own trip only, §4A.7). Confirm with management.
12. **Map provider for the app:** the web uses OpenStreetMap. The app's map is built with `react-native-maps`, which is Google Maps on Android and needs an API key for a store build (free up to a limit, then billed). Confirm Google Maps, and who owns the key, or ask for OpenStreetMap tiles instead.
13. **Resolved (2026-12-27):** employees and drivers see the vehicle only while their own trip is in progress (§4A.7). This replaced the 30-minute window before the scheduled start.
14. **Complaint anonymity:** what exactly is hidden when someone files anonymously, and may management see the submitter? The app's "Hide my name" switch says "The staff who handle it won't see who sent it", which matches what the web hides today; change it if management decides otherwise.
15. **Complaint priority and emergency contact:** should employees set priority at all, and what emergency contact should show for `safety` complaints?
16. **NITS details:** the open questions in §4A.13 (update rate, latest-position call, rate limit, speed and heading, meaning of "No Record Found", uptime, terms, dedicated accounts).
17. **Resolved (2026-12-20):** yes, employees request trips from the app in v1 (§4.2). Single-day requests first; recurring (date range) requests later.
18. **Attendance mode:** should users whose `attendanceMode()` is `biometric` see break and day check-out in the app? The server doesn't block them today (§6.4).
19. **More notifications:** should passengers (not only the requester) get a notification when a vehicle is assigned? It is not sent today (§9). (The requester is already notified on approve and reject.)
20. **App identity and accounts:** the Android package name and iOS bundle id (for example `org.rscbd.vems`; it can't be changed after publishing), and who owns the Expo account and the Firebase project that push notifications need.

---

## 15. Checklist before coding

- [ ] Open questions in §14 answered
- [x] Permission used for attendance decided (§14.6, resolved by the code)
- [ ] Attendance mode decided (§14.18); if biometric users are blocked, the server check added with a test
- [ ] Attendance plan updated (it still says "not yet implemented" and describes the old separate check-in)
- [x] NITS record fields confirmed from a live response (§4A.13)
- [ ] NITS update rate and rate limit confirmed (§4A.13)
- [x] NITS credentials in `.env` or per zone in the database, never in the app; logs masked
- [ ] Which vehicles have a tracker, with `vehicles.tracker_device_number` filled in
- [ ] Map provider for the app confirmed (§14.12; built with Google Maps on Android, API key still to create)
- [ ] Tracking retention and privacy text agreed with management (§4A.11)
- [x] `view-vehicle-tracking` and `track-trip-vehicle` in `RolePermissionSeeder` (`send-vehicle-location` only if phone sending is built)
- [x] Tracking window decided (§14.13: only while the user's own trip is in progress, 2026-12-27)
- [x] Trip requests in the app decided (§14.17: yes)
- [ ] Complaint anonymity wording and emergency contact agreed (§14.14–15)
- [ ] Status-change notification to complaint submitters added (§4.3A)
- [x] Trip state rules moved out of `TripStateController` into `TripStateService` (2026-12-20)
- [x] Passenger attendance rules moved out of `TripPassengerController` into `PassengerAttendanceService` (2026-12-20)
- [x] Trip vehicle location moved out of `TripVehicleLocationController` into `TripVehicleLocationService` (2026-12-20)
- [x] Sanctum added, login/me/logout with tests (2026-12-20)
- [ ] Package name and bundle id chosen (§14.20)
- [ ] Expo project (`eas init`, done 2026-12-27) and Firebase project set up, push tested on a phone (§9)
- [ ] Production API host and TLS confirmed
- [ ] Play Console account created
- [ ] Privacy policy drafted
- [ ] Pilot drivers named

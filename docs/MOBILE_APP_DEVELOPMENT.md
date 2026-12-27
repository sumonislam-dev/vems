# VEMS Mobile App: Development Guide

Status: **API built.** Sanctum login, logout and me (§6.1–6.3), the driver trip endpoints (list, detail, start, complete, passenger check-in/out/no-show, vehicle position), the employee attendance endpoints (today, breaks, day check-out, history), trip requests (form options, passenger search, request), complaints (options, file, list, detail), device registration with push notifications, the notifications inbox, and approvals for department heads and transport managers are built. **Mobile app started** (Expo SDK 58, `mobile/`): login, staying logged in, permission-based tabs, today's/upcoming/past trip lists, profile (2026-12-20), the trip detail screen with passengers, the driver's Start / Complete, and passenger check-in / check-out / no-show with an offline retry queue, including the employee's own check-in, today's attendance card on Home, the trip request form, the vehicle map on a started trip, complaints and feedback, the notifications inbox with an unread badge, trip approvals, and the push notification code (2026-12-27; pushes need the one-time setup in `mobile/README.md` and a development build).

This guide explains **how to build** the app: tools, setup, folder layout, and the order of work. **What** the app does (scope, endpoints, business rules, open questions) is in [MOBILE_APP_PLAN.md](MOBILE_APP_PLAN.md). Read the plan first. If the two documents disagree, fix the plan, because it is the source of truth for scope.

---

## 1. Summary

- **One app** for employees and drivers. After login, the screens shown depend on the user's permissions.
- **React Native + Expo (TypeScript)**, because the team already writes React 19 and TypeScript.
- **Laravel backend stays the same system.** We add a JSON API (`/api/v1`) with **Sanctum** token login next to the existing Inertia web routes.
- **No business rules in the app.** The app shows data and sends actions. The server decides what is allowed.
- **Android first**, iOS later from the same code.

---

## 2. Where things stand

| Area | State | Notes |
|---|---|---|
| JSON API for mobile | Started | Sanctum installed. `routes/api.php` has login, me, logout, and the trip endpoints (`/api/v1/trips...`). The `/api/*` routes in `routes/web.php` are session-only helpers for the web pages. |
| Roles and permissions | Ready | `employee` and `driver` already have the permissions the app needs (`RolePermissionSeeder`). |
| Trip state changes | Ready, shared | `TripStateService` (`approve`, `bulkApprove`, `reject`, `start`, `complete`, `cancel`, `cancelSeries`), called by `TripStateController`. Ready for the API. |
| Passenger check-in/out/no-show | Ready, shared | `PassengerAttendanceService` (`checkIn`, `checkOut`, `markNoShow`, `correctEvent`), called by `TripPassengerController`. Ready for the API. |
| Employee attendance | Ready, shared | Follows trips (`TripDayAttendance`): checking in on a counted trip opens the day. Today, breaks, day check-out and history in `AttendanceService`, called by the web `AttendanceController` and the API. |
| Complaints | Ready, shared | Filing and visibility in `ComplaintService`, called by `TripFeedbackController` and the API. Handling (`TripFeedbackStateController`) stays on the web. |
| Vehicle GPS | Ready (web) | NITS vendor API (`app/Services/VehicleTracking/`), `vehicle_locations` table, fleet map, `GET /trips/{trip}/vehicle-location`. The phone does **not** need to send GPS for vehicles with a tracker. |
| Notifications | Ready, with push | `TripNotifier` writes database notifications; the same ones are pushed to the user's phones through `ExpoPushChannel`. |

The plan was brought up to date with the code on 2026-12-20 (tracking built, attendance now follows trips, permission questions resolved).

---

## 3. Technology stack

### Mobile

| Need | Choice | Why |
|---|---|---|
| Framework | **Expo** (latest stable SDK) + React Native + TypeScript | Same language as the web app. Expo handles builds, updates and push. |
| Navigation | **Expo Router** | File-based routes, similar to `resources/js/pages/`. |
| Server data | **TanStack Query** | Caching, loading and error states, refetch on focus, retries. |
| HTTP | **`fetch` wrapper** (`src/api/client.ts`) | One client with base URL, token header, timeout and 401 handling. No axios needed. |
| Token storage | **expo-secure-store** | Encrypted storage. Never put the token in AsyncStorage. |
| Small app state | **Zustand** | Logged-in user and permissions. Don't add Redux. |
| Forms | **react-hook-form** + **zod** | Trip request and complaint forms. |
| Styling | **React Native `StyleSheet`** + the template's light/dark theme (`src/constants/theme.ts`) | Expo's SDK 58 docs no longer give a native NativeWind setup (their Tailwind guide is web-only), so the app keeps plain styles. Revisit if NativeWind support for the SDK is confirmed. |
| Maps | **react-native-maps** | Vehicle position on the trip. |
| Push | **expo-notifications** | Expo Push service (sends to FCM on Android, APNs on iOS). |
| Offline retry queue | **expo-sqlite** (`kv-store`) | Queued check-in/out/no-show when there is no signal. |
| Device ID / version | **expo-application**, **expo-device** | Send `X-App-Version` and device ID with each request. |
| QR scan (optional) | **expo-camera** | Fast passenger check-in later. |
| Build and release | **EAS Build**, **EAS Update** | Cloud builds of APK/AAB, and updates for JavaScript-only changes. |
| Tests | **Jest** + **React Native Testing Library** | API client, queue, and key screens. |

### Backend (this repo)

| Need | Choice |
|---|---|
| Token auth | **Laravel Sanctum** personal access tokens (`php artisan install:api`) |
| Response shape | **API Resources** (`app/Http/Resources/Api/V1/`) |
| Validation | **Form Requests**, reused from the web where they already exist |
| Authorization | Existing `permission:*` middleware + model scopes (`Trip::scopeVisibleTo()`) |
| Push sending | `device_tokens` table + our own `ExpoPushChannel` (no extra package), sent from the queue |
| Tests | **Pest** feature tests in `tests/Feature/Api/V1/` |

---

## 4. Repository layout

The backend API lives in this repo. The mobile app lives in a `mobile/` folder in the same repo, so API changes and app changes can go in one pull request.

```
vems/
  app/Http/Controllers/Api/V1/     # thin API controllers
  app/Http/Resources/Api/V1/       # JSON shapes
  app/Actions/ or app/Services/    # shared logic used by web AND API
  routes/api.php                   # /api/v1 routes
  tests/Feature/Api/V1/            # API tests
  mobile/                          # Expo app (own package.json, own node_modules)
```

The `mobile/` folder must stay separate from the web build:

- Add `'mobile'` to `ignores` in the root `eslint.config.js`. The app gets its own ESLint config.
- Add `mobile` to `.prettierignore` (the app has its own Prettier config).
- Root `tsconfig.json` already includes only `resources/js/**`, so no change is needed there.
- Do not use npm workspaces. Run `npm install` inside `mobile/` on its own.

---

## 5. Developer setup (Windows)

1. **Node.js** LTS (the same one the web app uses is fine).
2. **Android Studio** with an emulator (Pixel, recent Android), or a real Android phone with USB debugging.
3. **Expo account** (free), for EAS Build and push.
4. Install the EAS CLI: `npm install -g eas-cli`, then `eas login`.

### Let the phone reach your local Laravel

A phone or emulator cannot use `localhost` on your PC.

- Start Laravel on all interfaces: `php artisan serve --host=0.0.0.0 --port=8000`.
- **Android emulator:** use `http://10.0.2.2:8000`.
- **Real phone on the same Wi-Fi:** use your PC's LAN IP, for example `http://192.168.1.20:8000`. Allow port 8000 in Windows Firewall.
- Keep `composer dev` (or `php artisan queue:listen`) running, since notifications go through the queue.

Put the API URL in `mobile/.env` as `EXPO_PUBLIC_API_URL`. Never put secrets in the app. Anything in the app bundle can be read by users. EAS builds take the address from their profile in `mobile/eas.json` instead, and the login screen's **Change** can save another one on the phone (see "Server address" in `mobile/README.md`).

---

## 6. Backend: step by step

Do these on a feature branch, with tests for each step.

### 6.1 Install Sanctum and the API routes

**Done (2026-12-20).** Steps 6.1–6.3 are built: `routes/api.php`, `Api\V1\AuthController`, `Api\V1\LoginRequest`, `EnsureApiUserIsActive`, tests in `tests/Feature/Api/V1/AuthTest.php`. Sanctum was installed by hand (`composer require laravel/sanctum` plus `vendor:publish`) instead of `install:api`, because that command offers to run migrations on the dev database. The notes below are kept as the reference.

```bash
php artisan install:api
```

This installs Sanctum, adds the `personal_access_tokens` migration, creates `routes/api.php` and registers it in `bootstrap/app.php`. Then:

- Add the `HasApiTokens` trait to `App\Models\User`.
- Set token expiry (for example 30 days) in `config/sanctum.php` (`expiration`, in minutes), or per token in `createToken()`.

### 6.2 Route skeleton

```php
// routes/api.php
Route::prefix('v1')->name('api.v1.')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login'])
        ->middleware('throttle:6,1')->name('auth.login');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::get('auth/me', [AuthController::class, 'me']);
        Route::post('devices', [DeviceController::class, 'store']);

        Route::get('trips', [TripController::class, 'index']);
        Route::get('trips/{trip}', [TripController::class, 'show']);
        // ... the rest of MOBILE_APP_PLAN.md §6.2
    });
});
```

API controllers declare `permission:*` middleware with `HasMiddleware`, exactly like the web controllers.

### 6.3 Login

Use the same rules as the web login (`App\Http\Requests\Auth\LoginRequest`):

- `login` can be a **username or email**.
- Only users with `status = active` can log in.
- Rate-limit failed attempts.

On success, return a token plus the same user, roles and permissions the web gets from `HandleInertiaRequests`. Name each token after the device (`$user->createToken($deviceName)`) so a user can be logged out of one phone.

When a user is deactivated, delete their tokens (`$user->tokens()->delete()`) so the app logs out on the next request.

### 6.4 Move shared logic out of web controllers (important)

Today some rules live inside web controllers as `protected` methods. The API must not copy them. Move them into services or actions first, call them from the web controller, check the web tests still pass, and only then call them from the API.

| Logic | Lives in now | Move to (suggestion) |
|---|---|---|
| Start / complete / approve / reject / cancel | `TripStateController` | **Done:** `App\Services\TripStateService` |
| Passenger check-in/out/no-show and their checks (`authorizeAttendanceAction`, `ensureTripAcceptsAttendance`, ...) | `TripPassengerController` | **Done:** `App\Services\PassengerAttendanceService` |
| Employee attendance | `AttendanceController` + `TripDayAttendance` | **Done:** `App\Services\AttendanceService` (`TripDayAttendance` kept) |
| Trip request | `TripCreator` | Already shared, use it as it is |
| Complaints | `TripFeedbackController` | **Done:** `App\Services\ComplaintService` |
| Vehicle position for a trip | `TripVehicleLocationController` | **Done:** `App\Services\VehicleTracking\TripVehicleLocationService` (returns the JSON array as is) |

This is the step most likely to be skipped, and skipping it is the most likely way to cause bugs later.

### 6.5 API rules

- **JSON always.** API routes must return JSON errors (401, 403, 404, 422), never a redirect or an HTML page.
- **Dates** in ISO 8601 with the Dhaka offset, for example `2026-12-20T07:30:00+06:00`.
- **Lists** are paginated (`per_page` max 50).
- **Idempotency:** every write the app can retry (check-in/out, no-show, start, complete) accepts an `idempotency_key`. A repeated key returns the first result, not an error. The models already store and match the key for passenger and attendance events, but the passenger check-in controller checks status first, so the API must look up the key before the status check (plan §8). Trip start/complete need it added.
- **Version check:** the app sends `X-App-Version`. Add a middleware that returns `426` when the version is too old.
- **Resources only.** Never return a model directly, which would leak hidden columns.
- **No private documents** (NID, licence scans) in the API.

### 6.6 Push notifications

**Done.**

1. `device_tokens` (`user_id`, `personal_access_token_id`, `token` unique, `platform`, `device_name`, `last_seen_at`). Deleting the login (logout, expiry, deactivation) deletes the token.
2. `POST /api/v1/devices` saves or refreshes the token: call it after login and on every app start. `DELETE /api/v1/devices` stops pushes to the phone.
3. `ExpoPushChannel` sits next to `database` on `AlertNotification`, `TripStatusUpdated` and `ComplaintAssigned`, so recipients stay the same (`NotificationRecipients::withPermission()`).
4. `SendExpoPushNotifications` (queued) deletes a token when Expo reports `DeviceNotRegistered`.
5. The app reads `data.type` and the ids (`trip_id`, `complaint_id`) of a tapped push to open the screen, and `GET /api/v1/notifications` for the inbox. `data.notification_id` is the bell notification's id, so a tapped push marks it read.

### 6.7 Permissions

If the API needs a new permission, add it to `RolePermissionSeeder` only, and deploy with `php artisan permissions:update`. Never create permissions in a migration.

### 6.8 Tests

One Pest file per controller in `tests/Feature/Api/V1/`. For each endpoint, cover: success, 401 without a token, 403 without the permission, 403 for a driver on **another** driver's trip, 422 for invalid input, and a repeated `idempotency_key`.

---

## 7. Mobile app: step by step

### 7.1 Create the project

**Done (2026-12-20)** with Expo SDK 58:

```bash
npx create-expo-app@latest mobile --template default
cd mobile
npx expo install expo-secure-store expo-application @tanstack/react-query zustand
```

The template's demo screens and images were removed. Add the rest when their screens are built, always with `npx expo install` so versions match the SDK: `expo-notifications` (push, needs a development build), `react-native-maps`, `react-hook-form` and `zod` (forms).

Checks: `npm run typecheck`, `npm run lint`, `npx expo-doctor`. Running it: `mobile/README.md`.

### 7.2 Folder layout

SDK 58 keeps the routes in `src/app/`. Built so far: `_layout.tsx`, `sign-in.tsx`, `(tabs)/_layout.tsx`, `(tabs)/index.tsx`, `(tabs)/trips.tsx`, `(tabs)/profile.tsx`, `trips/[id].tsx` (trip detail with passengers, and Start / Complete with the optional odometer, fuel and cost fields, passenger check-in / check-out / no-show). Check-in and check-out send the phone's location (`expo-location`); the retry queue lives in `src/queue/` and is saved with `expo-sqlite/kv-store`. Home shows today's attendance card (`components/attendance-card.tsx`) to users with `capture-own-attendance`. `trips/new.tsx` is the trip request form, opened from the Trips tab (`create-trips`). The Complaints tab (`(tabs)/complaints.tsx`) lists the user's own complaints, or all of them with `view-complaints`; `complaints/new.tsx` files one and `complaints/[id].tsx` shows its status and the transport team's answer. Handling complaints stays on the web. The Notifications tab (`view-notifications`) is the web's bell: an unread badge on the tab (checked every minute and when the app comes back), tap to mark read and open the trip or complaint, and mark all as read.

```
mobile/
  src/app/                      # Expo Router screens
    _layout.tsx                 # providers: QueryClient; login gate with Stack.Protected
    sign-in.tsx
    (tabs)/_layout.tsx          # NativeTabs, shown by permission (Android: at most 5)
    (tabs)/index.tsx            # Home: today (attendance card for employees, today's trips)
    (tabs)/trips.tsx            # upcoming / history
    (tabs)/complaints.tsx
    (tabs)/notifications.tsx
    (tabs)/profile.tsx
    trips/[id].tsx              # trip detail, passengers, map
    trips/new.tsx               # trip request (employee)
    complaints/new.tsx          # file a complaint or feedback
    complaints/[id].tsx         # complaint status and answer
  src/
    api/client.ts               # fetch wrapper: base URL, Bearer token, X-App-Version, 401 → logout
    api/endpoints/*.ts          # one file per resource: trips.ts, attendance.ts, ...
    api/types.ts                # hand-written, mirrors the API Resources
    auth/store.ts               # Zustand: user, roles, permissions
    auth/can.ts                 # can('check-in-trips'), same idea as useCan() on the web
    queue/                      # offline retry queue for check-in/out
    push/register.ts            # get the Expo push token, POST /devices
    components/                 # shared UI
```

### 7.3 Rules for app code

- **Permissions decide the screens.** Use `can()` to show tabs and buttons. Hiding a button is for usability only. The server still checks.
- **No business rules in the app.** The app doesn't decide whether a trip can start. It sends the request and shows the server's message on 403/422.
- **Every write gets an `idempotency_key`** (a UUID made when the user taps, not when the request is sent).
- **Show dates in Asia/Dhaka.** Parse the ISO strings from the API. Don't use the phone's time zone setting for business times.
- **401 from any request** → clear the token and go to login.

### 7.4 Screen order (minimal MVP)

Build in this order. Each step should work end to end against the real API before moving on.

1. Login, logout, keep me logged in (token in secure store).
2. Profile / me, and permission-based tabs.
3. **Driver:** today's trips → trip detail with passengers → start / complete.
4. **Driver:** passenger check-in / check-out / no-show, with the retry queue. **Done** (2026-12-27).
5. **Employee:** my trips (upcoming and past) → trip detail → check in and out of my own trip while it is in progress. **Done** (2026-12-27, same buttons as the driver's, shown by `actions.can_check_in_self`).
6. **Employee:** today's attendance card (status, break, day check-out). No check-in button: the trip check-in opens the day. **Done** (2026-12-27). It also links to the trip that needs a check-in or check-out now. Its actions are sent online only (not queued); the key is reused after a lost connection, so a second tap can't record twice.
7. **Employee:** request a trip (no vehicle; Logistics assigns one later). Decided yes on 2026-12-20 (plan §14.17). Single-day first. **Done** (2026-12-27): trip type, priority, department, date and times, route, from/to, factories, passengers (search, groups, the user added by default), remarks and notes. Left to the website: date ranges, headcount by department, logistics, team number, and picking a vehicle.
8. **Both:** track the vehicle on the trip map (`track-trip-vehicle`), polling every 15 seconds. **Done** (2026-12-27): a small map on the trip and a full map (`trips/[id]/map.tsx`, `react-native-maps`), only for the trip's passengers and driver while it is in progress (`actions.can_track_vehicle`). Works in Expo Go; a store build needs a Google Maps API key for Android (the `react-native-maps` config plugin).
9. **Both:** complaints (file, list, detail). **Done** (2026-12-27): a Complaints tab, a form (trip, type, category, subject, details, optional driver and vehicle stars, hide my name) and a detail screen. A trip in progress or completed in the last 60 days has a "Report a problem or give feedback" button that opens the form with the trip chosen.
10. **Both:** notifications list, then push notifications. **Inbox done** (2026-12-27): `(tabs)/notifications.tsx` with the unread count as the tab badge; a notification with a `trip_id` or `complaint_id` opens that screen, the others say to see the website. **Push code done** (2026-12-27): `src/push/` asks once for permission (Android channel first), registers the Expo token with `POST /devices` on every start, shows pushes as banners while the app is open, refreshes the inbox and badge when one arrives, and on a tap marks it read (`notification_id` in the push data) and opens its trip or complaint, also when the tap started the app. Profile shows whether pushes are on, with "Turn on" / "Open settings". Expo Go skips all of it. Still to do: the one-time setup in `mobile/README.md` (package name, `eas init`, Firebase, development build) and a test on a phone. Android shows at most 5 tabs and there are now 5, so approvals have to go somewhere other than a new tab.

Approvals for department heads and transport managers (plan §4.3): **Done** (2026-12-27). Home shows "Awaiting your approval" (the count and the first 3, from `GET /approvals`) to users with `approve-trips`, `reject-trips` or `approve-department-trips`; "See all" opens `approvals.tsx`. Requests whose date has passed are marked. The trip screen has Approve (with a confirm) and Reject (a required reason the requester sees) from `actions.can_approve` / `actions.can_reject`, and a rejected trip shows its reason (`rejection_reason` in `TripDetailResource`).

### 7.5 Offline retry queue

Built for passenger check-in/out/no-show (`src/queue/passenger-queue.ts`, `use-queue-sync.ts`):

1. A tap saves the action with its `idempotency_key` and the tap time (`event_time`, with `+06:00`, see `src/lib/time.ts`). Check-in and check-out also save the location, taken at the tap. The queue is stored on the phone, per user.
2. It is sent at once, in order, one action at a time. On success it is removed and the passenger is updated in the cached trip.
3. On a network error, 401, 408, 429 or 5xx it stays and is retried when the network returns, when the app comes back to the front, and every 30 seconds.
4. The passenger shows the queued status with "Waiting for connection" (offline) or "Saving…".
5. A repeated `idempotency_key` returns the first result, so a retry of an action that did reach the server counts as success. Any other refusal (422, 403, 404) is removed from the queue and shown in a red card on the trip, with the server's message.
6. Logging out warns how many actions are not sent yet, and drops them. An expired login keeps them for the next login. Completing a trip warns while that trip still has unsent actions.

Tested in airplane mode on the Android emulator (2026-12-27), on a throwaway trip: a check-in made offline waited and was sent once the network came back, with the tap time and location; a check-in and a no-show queued offline survived killing the app and were sent in order at the next start, once each; a queued check-in the server refused (the passenger was already checked in) was dropped from the queue and shown in the red card with the server's message. The resend of an action that already reached the server is covered by the API tests (repeated `idempotency_key`).

---

## 8. Builds and release

### EAS profiles (`mobile/eas.json`)

| Profile | Output | Use |
|---|---|---|
| `development` | Dev client APK | Daily development on a phone, with fast refresh |
| `preview` | APK | Send to testers and pilot drivers directly; for now (2026-12-27) the only way the app is released |
| `production` | AAB | Upload to Google Play (not used yet) |

`preview` and `production` build in `EXPO_PUBLIC_API_URL=https://vems.rsc-bd.org` (EAS doesn't upload the gitignored `.env`). `development` has none, so its login screen asks for the server. A tester can switch a build to another server with **Change** on the login screen; the address is checked with `GET /api/v1/ping` first, and release builds accept `https://` only.

```bash
eas build --profile preview --platform android      # tester APK
eas build --profile production --platform android   # Play Store AAB
eas update --channel production --environment production -m "..."   # JavaScript-only fix, no store review
```

Native changes (new native packages, permissions, app icon) need a new store build. JavaScript and asset changes can go out with `eas update`. `expo-updates` is installed (2026-12-27): `runtimeVersion` uses the `fingerprint` policy, `preview` and `production` builds have their own channel, and the app checks at every cold start and when it comes back to the front (at most every 4 hours), then offers **Restart now** on Home once an update is downloaded (`src/updates/app-updates.tsx`). The Expo project `@rscitbds-team/rsc-vems` is linked and `updates.url` is set (2026-12-27), so builds from now on receive updates. `eas update` reads EAS environment variables, not `eas.json`'s `env`, so `EXPO_PUBLIC_API_URL` is also an EAS environment variable (`preview` and `production`) (release builds fall back to `https://vems.rsc-bd.org`). Setup and publishing: "Over-the-air updates" in `mobile/README.md`.

### Before the first release

- Production API on HTTPS (see `docs/DEPLOYMENT.md`; the queue worker must run for push).
- Google Play developer account (one-time fee), privacy policy URL, data safety form.
- App name, icon, splash screen, package name (for example `org.rscbd.vems`, which can't be changed after publishing).
- Pilot with 5–10 drivers on the internal testing track for one week. Add a mobile section to `docs/UAT_CHECKLIST.md`.

---

## 9. Definition of done for the MVP

- [x] Plan (`MOBILE_APP_PLAN.md`) updated: tracking sections and open questions in §14 (2026-12-27)
- [x] Sanctum installed, login/logout/me working, tests passing
- [x] Trip state rules moved out of `TripStateController` (`TripStateService`), web tests still passing
- [x] Passenger attendance rules moved out of `TripPassengerController` (`PassengerAttendanceService`)
- [x] Trip vehicle location moved out of `TripVehicleLocationController` (`TripVehicleLocationService`)
- [x] Driver endpoints (trips, start/complete, passenger attendance) with idempotency and tests
- [x] Attendance rules moved out of `AttendanceController` (`AttendanceService`)
- [x] Employee attendance endpoints (today, breaks, day check-out, history) with idempotency and tests
- [x] Trip request endpoints (options, passenger search, request) with tests
- [x] Complaint endpoints (options, file, list, detail) with tests
- [x] Push: `device_tokens`, Expo channel on the notifications, inbox endpoints
- [x] Approval endpoints (pending list, approve, reject) with tests
- [x] Expo app created (`mobile/`): login, secure token, permission-based tabs, trip lists, profile
- [ ] Expo app: the remaining screens in §7.4
- [x] Retry queue tested in airplane mode (2026-12-27, see §7.5)
- [ ] Preview APK tested by pilot drivers
- [ ] Production build on Google Play

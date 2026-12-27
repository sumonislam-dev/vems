# VEMS mobile app

The Expo (React Native) app for VEMS drivers and employees. It talks to the
Laravel API in this repo under `/api/v1`. Plan and build guide:
[docs/MOBILE_APP_PLAN.md](../docs/MOBILE_APP_PLAN.md),
[docs/MOBILE_APP_DEVELOPMENT.md](../docs/MOBILE_APP_DEVELOPMENT.md).

## Run it

```bash
cd mobile
npm install
cp .env.example .env        # then set EXPO_PUBLIC_API_URL
npx expo start              # press a for the Android emulator
```

In another terminal, start Laravel so the phone can reach it:

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

- Android emulator: `EXPO_PUBLIC_API_URL=http://<your PC's LAN IP>:8000`. Don't use
  `10.0.2.2` here: Expo Go reaches Metro on `10.0.2.2` and keeps 5 connections open to it,
  and Android's HTTP client (OkHttp) runs at most 5 requests per host name, whatever the
  port, so API calls to `10.0.2.2:8000` queue forever and time out as "Can't reach VEMS".
  The API must use a different host name from Metro. If you want `10.0.2.2` for the API
  (it doesn't change when your Wi-Fi does), start Expo with `npx expo start --localhost`
  so Metro uses `localhost` instead.
- Phone on the same Wi-Fi: `http://<your PC's LAN IP>:8000` (allow ports 8000 and 8081 in
  Windows Firewall). Metro is on the same IP here, so if requests time out, start Expo
  with `npx expo start --tunnel`.

Restart Expo with `npx expo start -c` after changing `.env` (it reads the file at start-up).
In development a failed request also logs the real error in the Expo terminal.

Expo Go runs everything except push notifications: Expo Go can't receive them, so the app
skips push there (Profile says so). Pushes need the installed app, a development build.

## Push notifications (one-time setup)

The code is in `src/push/`; the server side is `POST /api/v1/devices` and `ExpoPushChannel`.
To make pushes work:

1. Choose the Android package name and iOS bundle id, and set `android.package` and
   `ios.bundleIdentifier` in `app.json`. They can't change once the app is on Google Play.
2. `npx eas-cli@latest login`, then `npx eas-cli@latest init` in `mobile/`. This writes
   `extra.eas.projectId` into `app.json`; without it Profile says "Not set up in this build".
3. Firebase: create a project, add an Android app with the same package name, download
   `google-services.json` into `mobile/` and set `"android": { "googleServicesFile":
   "./google-services.json" }`.
4. Firebase project settings, Service accounts: generate a private key (keep it out of git)
   and upload it with `npx eas-cli@latest credentials` (Android, Google Service Account,
   FCM V1).
5. `npx expo install expo-dev-client`, then build:
   `npx eas-cli@latest build --profile development --platform android` (or
   `npx expo run:android` with Android Studio). Install it on a phone, or on an emulator
   with Google Play.
6. On the server: `PUSH_ENABLED=true` and a running queue worker (pushes go out from the
   queue). Test a push from https://expo.dev/notifications with the token in
   `device_tokens`.

## Checks

```bash
npm run typecheck
npm run lint
npx expo-doctor
```

## Layout

- `src/app/` Expo Router screens. `_layout.tsx` is the login gate; `(tabs)/` the tabs, shown by permission.
- `src/api/` the API client (`client.ts`), endpoints and hand-written response types.
- `src/auth/` the session store (token in SecureStore) and `useCan()`.
- `src/components/` shared UI.

Install packages with `npx expo install <package>` so the versions match the Expo SDK.

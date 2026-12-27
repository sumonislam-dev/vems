# VEMS mobile app

The Expo (React Native) app for VEMS drivers and employees. It talks to the
Laravel API in this repo under `/api/v1`. Plan and build guide:
[docs/MOBILE_APP_PLAN.md](../docs/MOBILE_APP_PLAN.md),
[docs/MOBILE_APP_DEVELOPMENT.md](../docs/MOBILE_APP_DEVELOPMENT.md).

## Run it

```bash
cd mobile
npm install
cp .env.example .env        # then set EXPO_PUBLIC_API_URL to your PC's address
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

## Server address

The app finds the server in this order:

1. An address saved on the phone with **Change** on the login screen. Choosing the
   built-in address again removes the saved one.
2. The address built into the app: `EXPO_PUBLIC_API_URL`, from `mobile/.env` in development
   and from the build profile in `eas.json` for EAS builds (`preview` and `production`:
   `https://vems.rsc-bd.org`). EAS doesn't upload `.env`, since it is gitignored.
3. Release builds without the variable (for example an update published without it) use
   `https://vems.rsc-bd.org` (`RELEASE_SERVER` in `src/server/server.ts`).
4. None (development only): the login screen asks for it.

An address is checked with `GET /api/v1/ping` before it is saved, and release builds accept
`https://` only (Android release builds refuse plain http anyway). Changing the server drops
passenger actions not yet sent to the old one, after a warning. The server only changes
while logged out; Profile shows which one is in use.

Moving VEMS to another machine needs no app change: point `vems.rsc-bd.org` at it in DNS. Only
a new domain needs a new build or an over-the-air update (below), with the new address in
`RELEASE_SERVER` (`src/server/server.ts`), `eas.json` and the EAS environment variables; keep the
old domain serving the API until phones have updated.

## Over-the-air updates

JavaScript and image changes reach installed apps without the Play Store, through `expo-updates`
and EAS Update. Native changes (a new native package, a permission, the icon) still need a new
build.

- The app checks at every cold start and downloads in the background; the update runs from the
  next cold start. It also checks when it comes back to the front, at most every 4 hours. Once an
  update is downloaded, Home shows "A new version of the app is ready" with **Restart now**; the
  app never restarts by itself, so nobody loses a half-filled form. Profile shows which update is
  running. (`src/updates/app-updates.tsx`; nothing runs in development or Expo Go.)
- `runtimeVersion` uses the `fingerprint` policy: an update only reaches builds with the same
  native code, and the runtime version changes by itself when native code changes.
- `preview` builds take updates from the `preview` channel, `production` builds from `production`
  (`eas.json`).

One-time setup (with the Expo account from the push setup):

1. `npx eas-cli@latest update:configure` adds `updates.url` (and the project id) to `app.json`.
   Until then `expo-updates` stays switched off.
2. `eas update` doesn't read `eas.json`'s `env`, so store the server address as an EAS
   environment variable too:
   `npx eas-cli@latest env:create --name EXPO_PUBLIC_API_URL --value https://vems.rsc-bd.org --environment preview --environment production --visibility plaintext`.
   (Release builds fall back to `https://vems.rsc-bd.org` in `src/server/server.ts` anyway.)
3. Make a new build: only builds made after step 1 receive updates.

Publish to the pilot phones first, then to everyone:

```bash
npx eas-cli@latest update --channel preview --environment preview -m "Fix the trip list"
npx eas-cli@latest update --channel production --environment production -m "Fix the trip list"
```

To test: install a preview APK, publish a small change to `preview`, then close and reopen the
app. It downloads on one launch and runs the update on the next, or shows the banner on Home.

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

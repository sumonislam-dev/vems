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

- Android emulator: `EXPO_PUBLIC_API_URL=http://10.0.2.2:8000`
- Phone on the same Wi-Fi: `http://<your PC's LAN IP>:8000` (allow port 8000 in Windows Firewall)

Restart `npx expo start` after changing `.env`. Expo Go is enough for now;
push notifications will need a development build (`eas build --profile development`).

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

import { isRunningInExpoGo } from 'expo';
import Constants from 'expo-constants';
import * as Device from 'expo-device';
import Storage from 'expo-sqlite/kv-store';
import type * as NotificationsModule from 'expo-notifications';
import { Linking, Platform } from 'react-native';
import { create } from 'zustand';

import { api } from '@/api/client';

/**
 * Push notifications on this phone: the permission, the Expo push token, and
 * registering it with the server (POST /devices). The server forgets the
 * token by itself when the user logs out or the login expires.
 *
 * Expo Go can't receive pushes (Android, since SDK 53): there the module is
 * never loaded and everything here is a no-op. Pushes need the installed app
 * (a development or store build) with an EAS project id.
 */

type Notifications = typeof NotificationsModule;

/**
 *   unavailable   Expo Go or web: pushes need the installed app
 *   unconfigured  no EAS project id in app.json (run eas init)
 *   undetermined  the user hasn't been asked yet
 *   denied        turned off; `canAskAgain` says whether the app may ask again
 *   on            the token is registered with the server
 *   error         the token or the server request failed; tried again on the next start
 */
export type PushStatus = 'unavailable' | 'unconfigured' | 'undetermined' | 'denied' | 'on' | 'error';

type PushState = { status: PushStatus; canAskAgain: boolean };

/** For the profile screen */
export const usePushStatus = create<PushState>(() => ({
  status: pushSupported() ? 'undetermined' : 'unavailable',
  canAskAgain: true,
}));

/** The Android channel every push from the server goes to (Expo's default channel id) */
export const ANDROID_CHANNEL_ID = 'default';

/** Set once the app has asked on its own: after that only "Turn on" in Profile asks */
const ASKED_KEY = 'vems.push.asked';

export function pushSupported(): boolean {
  return Platform.OS !== 'web' && !isRunningInExpoGo();
}

let modulePromise: Promise<Notifications | null> | null = null;

/** expo-notifications, loaded only outside Expo Go: importing it there logs warnings */
export function loadNotifications(): Promise<Notifications | null> {
  modulePromise ??= pushSupported() ? import('expo-notifications') : Promise.resolve(null);

  return modulePromise;
}

function projectId(): string | undefined {
  const fromConfig = Constants.expoConfig?.extra?.eas?.projectId as string | undefined;

  return fromConfig ?? Constants.easConfig?.projectId ?? undefined;
}

/**
 * Makes sure this phone gets pushes for the logged-in user: creates the
 * Android channel (the Android 13+ permission prompt needs one), asks for
 * permission when the system still allows asking, then sends the token to
 * the server. Called after login and on every start, which also keeps the
 * token's last_seen_at fresh.
 *
 * ask: 'once' asks only the first time on this phone, so a dismissed
 * prompt doesn't come back on every start; 'now' is the user's own tap.
 */
export async function registerForPush({ ask }: { ask: 'once' | 'now' }): Promise<PushStatus> {
  const Notifications = await loadNotifications();
  if (!Notifications) return setStatus('unavailable');

  if (Platform.OS === 'android') {
    await Notifications.setNotificationChannelAsync(ANDROID_CHANNEL_ID, {
      name: 'Trips and requests',
      description: 'Approvals, vehicles, cancellations and complaints',
      importance: Notifications.AndroidImportance.HIGH,
    });
  }

  let permission = await Notifications.getPermissionsAsync();
  const mayAsk = ask === 'now' || !Storage.getItemSync(ASKED_KEY);
  if (!isAllowed(Notifications, permission) && mayAsk && permission.canAskAgain) {
    Storage.setItemSync(ASKED_KEY, '1');
    permission = await Notifications.requestPermissionsAsync();
  }
  if (!isAllowed(Notifications, permission)) {
    return setStatus(permission.canAskAgain ? 'undetermined' : 'denied', permission.canAskAgain);
  }

  const id = projectId();
  if (!id) {
    if (__DEV__) console.warn('[push] No EAS project id in app.json (extra.eas.projectId): run `eas init` in mobile/.');
    return setStatus('unconfigured');
  }

  try {
    const { data: token } = await Notifications.getExpoPushTokenAsync({ projectId: id });
    await api('/devices', {
      method: 'POST',
      body: {
        token,
        platform: Platform.OS === 'ios' ? 'ios' : 'android',
        device_name: Device.deviceName ?? Device.modelName ?? null,
      },
    });

    return setStatus('on');
  } catch (error) {
    if (__DEV__) console.warn('[push] Could not register for pushes', error);

    return setStatus('error');
  }
}

/**
 * For the profile screen's "Turn on": asks again if the system still
 * allows it, otherwise opens the app's settings, where only the user can
 * turn notifications back on.
 */
export async function turnOnPush(): Promise<void> {
  if (usePushStatus.getState().canAskAgain) {
    await registerForPush({ ask: 'now' });
  } else {
    await Linking.openSettings();
  }
}

function isAllowed(Notifications: Notifications, permission: NotificationsModule.NotificationPermissionsStatus): boolean {
  return permission.granted || permission.ios?.status === Notifications.IosAuthorizationStatus.PROVISIONAL;
}

function setStatus(status: PushStatus, canAskAgain = true): PushStatus {
  usePushStatus.setState({ status, canAskAgain });

  return status;
}

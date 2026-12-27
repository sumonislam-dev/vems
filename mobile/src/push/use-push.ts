import { router } from 'expo-router';
import type * as NotificationsModule from 'expo-notifications';
import { useEffect } from 'react';
import { AppState } from 'react-native';

import { markNotificationRead, notificationsKey } from '@/api/endpoints/notifications';
import { tripQueryKey } from '@/api/endpoints/trips';
import { queryClient } from '@/api/query-client';
import { loadNotifications, registerForPush, usePushStatus } from '@/push/push';

/** Taps already acted on, so the launch tap isn't handled again by a later check */
const handled = new Set<string>();

/**
 * While someone is logged in: registers the phone for pushes, refreshes the
 * inbox and badge when a push arrives, and opens the push's trip or
 * complaint when it is tapped (also when the tap started the app). Does
 * nothing in Expo Go.
 */
export function usePushNotifications(userId: number | undefined): void {
  useEffect(() => {
    if (userId === undefined) return;

    let cancelled = false;
    const subscriptions: { remove: () => void }[] = [];

    void (async () => {
      const Notifications = await loadNotifications();
      if (!Notifications || cancelled) return;

      // Shown while the app is open too, as a banner
      Notifications.setNotificationHandler({
        handleNotification: async () => ({
          shouldShowBanner: true,
          shouldShowList: true,
          shouldPlaySound: true,
          shouldSetBadge: false,
        }),
      });

      subscriptions.push(
        Notifications.addNotificationReceivedListener((notification) => refresh(notification)),
        Notifications.addNotificationResponseReceivedListener((response) => open(response)),
      );

      // A tap that started the app happened before the listener existed
      const launch = await Notifications.getLastNotificationResponseAsync();
      if (launch && !cancelled) {
        open(launch);
        await Notifications.clearLastNotificationResponseAsync();
      }

      await registerForPush({ ask: 'once' });
    })();

    // Back from the phone settings, where notifications may have been turned on
    const appState = AppState.addEventListener('change', (state) => {
      const { status } = usePushStatus.getState();
      if (state === 'active' && (status === 'undetermined' || status === 'denied')) {
        void registerForPush({ ask: 'once' });
      }
    });
    subscriptions.push(appState);

    return () => {
      cancelled = true;
      subscriptions.forEach((subscription) => subscription.remove());
    };
  }, [userId]);
}

type PushData = { trip_id?: unknown; complaint_id?: unknown; notification_id?: unknown };

function dataOf(notification: NotificationsModule.Notification): PushData {
  return (notification.request.content.data ?? {}) as PushData;
}

/** A push arrived: the inbox, the badge and its trip may have changed */
function refresh(notification: NotificationsModule.Notification): void {
  void queryClient.invalidateQueries({ queryKey: notificationsKey });

  const { trip_id: tripId } = dataOf(notification);
  if (typeof tripId === 'number') {
    void queryClient.invalidateQueries({ queryKey: tripQueryKey(tripId) });
    void queryClient.invalidateQueries({ queryKey: ['trips'] });
  }
}

/** A push was tapped: mark it read in the inbox, then open its screen */
function open(response: NotificationsModule.NotificationResponse): void {
  const key = response.notification.request.identifier;
  if (handled.has(key)) return;
  handled.add(key);

  const { trip_id: tripId, complaint_id: complaintId, notification_id: notificationId } = dataOf(response.notification);

  if (typeof notificationId === 'string') {
    markNotificationRead(notificationId)
      .catch(() => undefined)
      .finally(() => void queryClient.invalidateQueries({ queryKey: notificationsKey }));
  }

  if (typeof complaintId === 'number') {
    router.push({ pathname: '/complaints/[id]', params: { id: complaintId } });
  } else if (typeof tripId === 'number') {
    router.push({ pathname: '/trips/[id]', params: { id: tripId } });
  } else {
    router.navigate('/notifications');
  }
}

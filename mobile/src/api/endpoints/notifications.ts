import { useQuery, type InfiniteData, type QueryClient } from '@tanstack/react-query';

import { api } from '@/api/client';
import type { AppNotification, Paginated } from '@/api/types';

/** GET /notifications: a page, plus the unread count for the badge */
export type NotificationPage = Paginated<AppNotification> & {
  meta: Paginated<AppNotification>['meta'] & { unread_count: number };
};

export const notificationsKey = ['notifications'] as const;
export const notificationListKey = ['notifications', 'list'] as const;
export const unreadCountKey = ['notifications', 'unread-count'] as const;

/** Newest first, 20 a page */
export function listNotifications(page = 1): Promise<NotificationPage> {
  return api('/notifications', { query: { page, per_page: 20 } });
}

export function markNotificationRead(id: string): Promise<unknown> {
  return api(`/notifications/${id}/read`, { method: 'POST' });
}

export function markAllNotificationsRead(): Promise<unknown> {
  return api('/notifications/read-all', { method: 'POST' });
}

/**
 * The number of unread notifications, for the tab badge. Asks for one item
 * only: the count comes in meta. Checked again every minute while the app
 * is open, and whenever it comes back to the foreground.
 */
export function useUnreadCount(enabled: boolean) {
  return useQuery({
    queryKey: unreadCountKey,
    queryFn: async () => {
      const page = await api<NotificationPage>('/notifications', { query: { per_page: 1 } });

      return page.meta.unread_count;
    },
    enabled,
    refetchInterval: 60_000,
  });
}

/**
 * Shows notifications as read straight away, before the server answers:
 * `id` for one unread notification, or every one when it is left out. The
 * caller refetches afterwards, which also undoes this if the request failed.
 */
export function markReadInCache(queryClient: QueryClient, id?: string): void {
  const now = new Date().toISOString();

  queryClient.setQueryData<InfiniteData<NotificationPage>>(notificationListKey, (data) =>
    data
      ? {
          ...data,
          pages: data.pages.map((page) => ({
            ...page,
            data: page.data.map((notification) => {
              if (notification.read_at || (id && notification.id !== id)) return notification;
              return { ...notification, read_at: now };
            }),
          })),
        }
      : data,
  );
  queryClient.setQueryData<number>(unreadCountKey, (count) =>
    count === undefined ? count : id ? Math.max(0, count - 1) : 0,
  );
}

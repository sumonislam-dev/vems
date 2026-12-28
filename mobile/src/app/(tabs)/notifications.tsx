import { useInfiniteQuery, useMutation, useQueryClient } from '@tanstack/react-query';
import { router, useFocusEffect } from 'expo-router';
import { useCallback } from 'react';
import { FlatList, Pressable, RefreshControl, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import {
  listNotifications,
  markAllNotificationsRead,
  markNotificationRead,
  markReadInCache,
  notificationListKey,
  notificationsKey,
  unreadCountKey,
  useUnreadCount,
} from '@/api/endpoints/notifications';
import type { AppNotification } from '@/api/types';
import { NotificationRow, notificationTarget } from '@/components/notification-row';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Loading, Message } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { dhakaTimestamp } from '@/lib/time';

/**
 * The notifications inbox, the same list as the web's bell: newest first,
 * unread ones marked. Tapping one marks it read and opens its trip or
 * complaint; the rest only have details on the website.
 */
export default function NotificationsScreen() {
  const theme = useTheme();
  const queryClient = useQueryClient();
  const unreadCount = useUnreadCount(true).data ?? 0;
  const query = useInfiniteQuery({
    queryKey: notificationListKey,
    queryFn: async ({ pageParam }) => {
      const page = await listNotifications(pageParam);
      // The list knows the unread count too: keep the tab badge in step
      queryClient.setQueryData(unreadCountKey, page.meta.unread_count);

      return page;
    },
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });
  const notifications = query.data?.pages.flatMap((page) => page.data) ?? [];
  const today = dhakaTimestamp().slice(0, 10);

  // Tabs stay mounted: catch up on what arrived while another tab was shown
  useFocusEffect(
    useCallback(() => {
      void queryClient.refetchQueries({ queryKey: notificationListKey, stale: true });
    }, [queryClient]),
  );

  // On failure, refetch: that puts back what the server really has
  const resync = () => void queryClient.invalidateQueries({ queryKey: notificationsKey });
  const markRead = useMutation({
    mutationFn: markNotificationRead,
    onMutate: (id) => markReadInCache(queryClient, id),
    onError: resync,
  });
  const markAllRead = useMutation({
    mutationFn: markAllNotificationsRead,
    onMutate: () => markReadInCache(queryClient),
    onError: resync,
  });

  const open = (notification: AppNotification) => {
    if (!notification.read_at) markRead.mutate(notification.id);

    const target = notificationTarget(notification);
    if (target) router.push(target);
  };

  const header = (
    <View style={styles.header}>
      <ThemedText type="subtitle">Notifications</ThemedText>
      <View style={styles.headerRow}>
        <ThemedText themeColor="textSecondary" style={styles.fill}>
          {unreadCount > 0 ? `${unreadCount} unread` : 'Trip approvals, vehicles, cancellations and complaints.'}
        </ThemedText>
        {unreadCount > 0 ? (
          <Pressable
            accessibilityRole="button"
            onPress={() => markAllRead.mutate()}
            disabled={markAllRead.isPending}
            hitSlop={Spacing.two}>
            <ThemedText type="smallBold" style={{ color: theme.primary }}>
              Mark all as read
            </ThemedText>
          </Pressable>
        ) : null}
      </View>
    </View>
  );

  return (
    <ThemedView style={styles.fill}>
      <SafeAreaView style={styles.fill} edges={['top']}>
        <FlatList
          data={notifications}
          keyExtractor={(notification) => notification.id}
          renderItem={({ item }) => <NotificationRow notification={item} today={today} onPress={open} />}
          contentContainerStyle={styles.content}
          ListHeaderComponent={header}
          ListEmptyComponent={
            query.isPending ? (
              <Loading />
            ) : query.isError ? (
              <Message tone="error" text={query.error.message} onRetry={() => void query.refetch()} />
            ) : (
              <Message text="No notifications yet." />
            )
          }
          ListFooterComponent={query.isFetchingNextPage ? <Loading /> : undefined}
          onEndReached={() => {
            if (query.hasNextPage && !query.isFetchingNextPage) void query.fetchNextPage();
          }}
          onEndReachedThreshold={0.5}
          refreshControl={
            <RefreshControl
              refreshing={query.isRefetching && !query.isFetchingNextPage}
              onRefresh={() => void query.refetch()}
              tintColor={theme.primary}
            />
          }
        />
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.two },
  header: { gap: Spacing.one, marginBottom: Spacing.two },
  headerRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: Spacing.two },
});

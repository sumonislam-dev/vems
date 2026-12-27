import { Pressable, StyleSheet, View } from 'react-native';

import type { AppNotification } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatTimestamp, humanize } from '@/lib/format';

/** A short title for each kind of notification the server sends */
function notificationTitle(notification: AppNotification): string {
  switch (notification.type) {
    case 'trip_status_updated':
      return notification.payload.status === 'rejected' ? 'Trip rejected' : 'Trip approved';
    case 'trip_requested':
      return 'Trip request to approve';
    case 'trip_needs_vehicle':
      return 'Trip needs a vehicle';
    case 'trip_vehicle_assigned':
      return 'Vehicle assigned';
    case 'trip_cancelled':
      return 'Trip cancelled';
    case 'trips_need_attention':
      return 'Trips need attention';
    case 'complaint_submitted':
      return 'New complaint';
    case 'complaint_assigned':
      return 'Complaint assigned to you';
    case 'document_expiry':
      return 'Documents expiring';
    default:
      return humanize(notification.type) || 'Notification';
  }
}

/** Whether the app has a screen for it: a trip or a complaint */
export function notificationTarget(
  notification: AppNotification,
): { pathname: '/trips/[id]' | '/complaints/[id]'; params: { id: number } } | null {
  const { trip_id: tripId, complaint_id: complaintId } = notification.payload;
  if (typeof complaintId === 'number') return { pathname: '/complaints/[id]', params: { id: complaintId } };
  if (typeof tripId === 'number') return { pathname: '/trips/[id]', params: { id: tripId } };

  return null;
}

type Props = {
  notification: AppNotification;
  /** Today in Dhaka ("2026-12-27"): today's notifications show the time only */
  today: string;
  onPress: (notification: AppNotification) => void;
};

/**
 * One notification: a dot and bold title while unread, the time, and the
 * message. Tapping marks it read and opens its trip or complaint.
 */
export function NotificationRow({ notification, today, onPress }: Props) {
  const theme = useTheme();
  const unread = !notification.read_at;
  const hasScreen = notificationTarget(notification) !== null;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${unread ? 'Unread. ' : ''}${notificationTitle(notification)}. ${notification.message ?? ''}`}
      onPress={() => onPress(notification)}
      style={({ pressed }) => [
        styles.row,
        { backgroundColor: unread ? theme.backgroundElement : theme.background, borderColor: theme.border },
        { opacity: pressed ? 0.7 : 1 },
      ]}>
      <View style={[styles.dot, { backgroundColor: unread ? theme.primary : 'transparent' }]} />
      <View style={styles.body}>
        <View style={styles.header}>
          <ThemedText type={unread ? 'smallBold' : 'small'} style={styles.title} numberOfLines={1}>
            {notificationTitle(notification)}
          </ThemedText>
          <ThemedText type="small" themeColor="textSecondary">
            {formatTimestamp(notification.created_at, today)}
          </ThemedText>
        </View>
        <ThemedText type="small" themeColor={unread ? 'text' : 'textSecondary'}>
          {notification.message}
        </ThemedText>
        {hasScreen ? null : (
          <ThemedText type="small" themeColor="textSecondary" style={styles.hint}>
            See the details on the website.
          </ThemedText>
        )}
      </View>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  row: {
    flexDirection: 'row',
    gap: Spacing.two,
    padding: Spacing.three,
    borderRadius: Spacing.three,
    borderWidth: StyleSheet.hairlineWidth,
  },
  dot: { width: 8, height: 8, borderRadius: 4, marginTop: 7 },
  body: { flex: 1, gap: Spacing.one },
  header: { flexDirection: 'row', justifyContent: 'space-between', gap: Spacing.two },
  title: { flex: 1 },
  hint: { fontStyle: 'italic' },
});

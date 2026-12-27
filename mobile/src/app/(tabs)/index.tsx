import { useQueryClient } from '@tanstack/react-query';
import { StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { attendanceTodayKey } from '@/api/endpoints/attendance';
import { approvalsKey } from '@/api/endpoints/trips';
import { useCan } from '@/auth/can';
import { useAuth } from '@/auth/store';
import { ApprovalsCard } from '@/components/approvals-card';
import { AttendanceCard } from '@/components/attendance-card';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { TripList } from '@/components/trip-list';
import { Card } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { humanize } from '@/lib/format';
import { UpdateBanner } from '@/updates/app-updates';

/**
 * Today: a greeting, today's attendance, trip requests waiting for the
 * user's approval, then today's trips (to drive or to ride)
 */
export default function HomeScreen() {
  const user = useAuth((state) => state.user);
  const roles = useAuth((state) => state.roles);
  const can = useCan();
  const queryClient = useQueryClient();
  const showAttendance = can('capture-own-attendance');
  const showApprovals = can(['approve-trips', 'reject-trips', 'approve-department-trips']);

  const greeting = (
    <View style={styles.header}>
      <ThemedText type="subtitle">Hello, {user?.name.split(' ')[0]}</ThemedText>
      <ThemedText themeColor="textSecondary">
        {[roles.map(humanize).join(', '), user?.department?.name].filter(Boolean).join(' · ')}
      </ThemedText>
      <UpdateBanner />
      {showAttendance ? <AttendanceCard /> : null}
      {showApprovals ? <ApprovalsCard /> : null}
      {can(['view-trips', 'view-own-trips']) ? (
        <ThemedText type="smallBold" style={showApprovals ? styles.afterSection : undefined}>
          Today&apos;s trips
        </ThemedText>
      ) : null}
    </View>
  );

  return (
    <ThemedView style={styles.container}>
      <SafeAreaView style={styles.container} edges={['top']}>
        {can(['view-trips', 'view-own-trips']) ? (
          <TripList
            scope="today"
            header={greeting}
            onRefresh={() => {
              if (showAttendance) void queryClient.invalidateQueries({ queryKey: attendanceTodayKey });
              if (showApprovals) void queryClient.invalidateQueries({ queryKey: approvalsKey });
            }}
          />
        ) : (
          <View style={styles.padded}>
            {greeting}
            <Card>
              <ThemedText>Your account has no trip access in the app.</ThemedText>
            </Card>
          </View>
        )}
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  header: { gap: Spacing.one, marginBottom: Spacing.two },
  afterSection: { marginTop: Spacing.three },
  padded: { padding: Spacing.three, gap: Spacing.three },
});

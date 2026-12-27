import { useQueryClient } from '@tanstack/react-query';
import { StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { attendanceTodayKey } from '@/api/endpoints/attendance';
import { useCan } from '@/auth/can';
import { useAuth } from '@/auth/store';
import { AttendanceCard } from '@/components/attendance-card';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { TripList } from '@/components/trip-list';
import { Card } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { humanize } from '@/lib/format';

/** Today: a greeting, today's attendance, then today's trips (to drive or to ride) */
export default function HomeScreen() {
  const user = useAuth((state) => state.user);
  const roles = useAuth((state) => state.roles);
  const can = useCan();
  const queryClient = useQueryClient();
  const showAttendance = can('capture-own-attendance');

  const greeting = (
    <View style={styles.header}>
      <ThemedText type="subtitle">Hello, {user?.name.split(' ')[0]}</ThemedText>
      <ThemedText themeColor="textSecondary">
        {[roles.map(humanize).join(', '), user?.department?.name].filter(Boolean).join(' · ')}
      </ThemedText>
      {showAttendance ? <AttendanceCard /> : null}
      {can(['view-trips', 'view-own-trips']) ? <ThemedText type="smallBold">Today&apos;s trips</ThemedText> : null}
    </View>
  );

  return (
    <ThemedView style={styles.container}>
      <SafeAreaView style={styles.container} edges={['top']}>
        {can(['view-trips', 'view-own-trips']) ? (
          <TripList
            scope="today"
            header={greeting}
            onRefresh={showAttendance ? () => void queryClient.invalidateQueries({ queryKey: attendanceTodayKey }) : undefined}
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
  padded: { padding: Spacing.three, gap: Spacing.three },
});

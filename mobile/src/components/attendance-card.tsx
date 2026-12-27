import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import * as Crypto from 'expo-crypto';
import { Link } from 'expo-router';
import { useRef } from 'react';
import { ActivityIndicator, Alert, Pressable, StyleSheet, View } from 'react-native';

import { ApiError } from '@/api/client';
import {
  attendanceTodayKey,
  getAttendanceToday,
  recordAttendance,
  type AttendanceAction,
} from '@/api/endpoints/attendance';
import type { AttendanceStatus, AttendanceToday, AttendanceTripRow } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Button, Card, StatusBadge } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatTimestamp } from '@/lib/format';
import { currentPosition } from '@/lib/location';

const STATUS_LABELS: Record<AttendanceStatus, string> = {
  not_checked_in: 'Not started',
  checked_in: 'Working',
  on_break: 'On a break',
  checked_out: 'Day ended',
};

const TRIP_ACTION_LABELS: Record<NonNullable<AttendanceTripRow['action']>, string> = {
  start: 'Start the trip',
  check_in: 'Check in on the trip',
  check_out: 'Check out on the trip',
};

/**
 * Today's attendance on Home: the day's status, Start / End break and
 * End day. There is no check-in button: checking in on a counted trip
 * opens the day (the server decides which trips count).
 *
 * Every action sends the phone's location and an idempotency_key. The key
 * is kept after a lost connection, so tapping again can't record the
 * action twice; it is dropped once the server answers.
 */
export function AttendanceCard() {
  const theme = useTheme();
  const queryClient = useQueryClient();
  const query = useQuery({ queryKey: attendanceTodayKey, queryFn: getAttendanceToday });
  const keys = useRef<Partial<Record<AttendanceAction, string>>>({});

  const mutation = useMutation({
    mutationFn: async (action: AttendanceAction) => {
      const position = await currentPosition();
      const key = (keys.current[action] ??= Crypto.randomUUID());

      return recordAttendance(action, {
        idempotency_key: key,
        latitude: position.latitude,
        longitude: position.longitude,
        gps_accuracy_meters: position.accuracy ?? undefined,
      });
    },
    onSuccess: (result, action) => {
      delete keys.current[action];
      queryClient.setQueryData<AttendanceToday>(attendanceTodayKey, (old) =>
        old ? { ...old, status: result.data.status, day: { ...old.day, ...result.data }, actions: result.actions } : old,
      );
      void queryClient.invalidateQueries({ queryKey: attendanceTodayKey });
      if (action === 'check_out') {
        // Ending the day also checks the user out of trips still running
        void queryClient.invalidateQueries({ queryKey: ['trips'] });
        void queryClient.invalidateQueries({ queryKey: ['trip'] });
      }
    },
    onError: (error, action) => {
      // The server answered (refused), so a new tap is a new action
      if (error instanceof ApiError && error.status !== 0) delete keys.current[action];
      void queryClient.invalidateQueries({ queryKey: attendanceTodayKey });
    },
  });

  if (query.isPending) {
    return (
      <Card style={styles.card}>
        <ActivityIndicator color={theme.primary} />
      </Card>
    );
  }

  if (query.isError) {
    return (
      <Card style={styles.card}>
        <ThemedText type="smallBold">Today&apos;s attendance</ThemedText>
        <ThemedText type="small" style={{ color: theme.danger }}>
          {query.error.message}
        </ThemedText>
        <Button title="Try again" variant="secondary" onPress={() => void query.refetch()} />
      </Card>
    );
  }

  const today = query.data;
  const { day, actions } = today;
  const time = (value: string | null | undefined) => formatTimestamp(value, today.date);
  const started = day?.check_in_at ? `Started at ${time(day.check_in_at)}${day.trip ? ` on ${day.trip.trip_number}` : ''}` : null;
  const nextTrip = today.trips.find((row) => row.state === 'current' && row.action);

  let headline: string;
  const details: string[] = [];

  switch (today.status) {
    case 'not_checked_in':
      headline = "Your day hasn't started";
      details.push('It starts when you check in on a training, inspection, complaints or incident inspection trip.');
      break;
    case 'checked_in':
      headline = started ?? 'Working';
      if (day && day.break_minutes > 0) details.push(`Breaks so far: ${formatMinutes(day.break_minutes)}`);
      break;
    case 'on_break': {
      const breakStart = day?.events?.filter((event) => event.is_valid && event.event_type === 'break_start').pop();
      headline = breakStart?.event_time ? `On a break since ${time(breakStart.event_time)}` : 'On a break';
      if (started) details.push(started);
      break;
    }
    case 'checked_out':
      headline = day?.check_out_at ? `Day ended at ${time(day.check_out_at)}` : 'Day ended';
      if (day?.net_minutes != null) {
        details.push(
          `Worked ${formatMinutes(day.net_minutes)}${day.overtime_minutes > 0 ? ` · Overtime ${formatMinutes(day.overtime_minutes)}` : ''}`,
        );
      }
      if (started) details.push(started);
      break;
  }

  const confirmCheckOut = () =>
    Alert.alert('End your day?', "You'll also be checked out of any trip you're still on.", [
      { text: 'Cancel', style: 'cancel' },
      { text: 'End day', style: 'destructive', onPress: () => mutation.mutate('check_out') },
    ]);

  const busy = mutation.isPending;

  return (
    <Card style={styles.card}>
      <View style={styles.titleRow}>
        <ThemedText type="smallBold" themeColor="textSecondary">
          Today&apos;s attendance
        </ThemedText>
        <StatusBadge status={today.status} label={STATUS_LABELS[today.status]} />
      </View>

      <ThemedText type="subtitle" style={styles.headline}>
        {headline}
      </ThemedText>
      {details.map((line) => (
        <ThemedText key={line} type="small" themeColor="textSecondary">
          {line}
        </ThemedText>
      ))}

      {nextTrip?.action ? (
        // Link asChild needs one style object, not an array
        <Link href={{ pathname: '/trips/[id]', params: { id: nextTrip.trip_id } }} asChild>
          <Pressable
            accessibilityRole="link"
            style={StyleSheet.flatten([styles.nextTrip, { borderColor: theme.border }])}>
            <ThemedText type="small" themeColor="textSecondary">
              Now · {nextTrip.start_time} · {nextTrip.trip_number}
            </ThemedText>
            <ThemedText type="smallBold" style={{ color: theme.primary }}>
              {TRIP_ACTION_LABELS[nextTrip.action]} ›
            </ThemedText>
          </Pressable>
        </Link>
      ) : null}

      {mutation.error ? (
        <ThemedText type="small" style={{ color: theme.danger }} accessibilityRole="alert">
          {mutation.error.message}
        </ThemedText>
      ) : null}

      {actions.can_start_break || actions.can_end_break || actions.can_check_out ? (
        <View style={styles.buttons}>
          {actions.can_start_break ? (
            <View style={styles.button}>
              <Button
                title="Start break"
                variant="secondary"
                loading={busy && mutation.variables === 'break_start'}
                disabled={busy}
                onPress={() => mutation.mutate('break_start')}
              />
            </View>
          ) : null}
          {actions.can_end_break ? (
            <View style={styles.button}>
              <Button
                title="End break"
                loading={busy && mutation.variables === 'break_end'}
                disabled={busy}
                onPress={() => mutation.mutate('break_end')}
              />
            </View>
          ) : null}
          {actions.can_check_out ? (
            <View style={styles.button}>
              <Button
                title="End day"
                variant={actions.can_end_break ? 'secondary' : 'primary'}
                loading={busy && mutation.variables === 'check_out'}
                disabled={busy}
                onPress={confirmCheckOut}
              />
            </View>
          ) : null}
        </View>
      ) : null}
    </Card>
  );
}

/** 470 → "7h 50m", 25 → "25m" */
function formatMinutes(minutes: number): string {
  const hours = Math.floor(minutes / 60);
  const rest = minutes % 60;

  return hours > 0 ? `${hours}h ${rest}m` : `${rest}m`;
}

const styles = StyleSheet.create({
  card: { marginBottom: Spacing.two },
  titleRow: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center' },
  headline: { fontSize: 22, lineHeight: 28 },
  nextTrip: {
    borderWidth: 1,
    borderRadius: Spacing.two,
    padding: Spacing.two,
    gap: 2,
  },
  buttons: { flexDirection: 'row', gap: Spacing.two, marginTop: Spacing.one },
  button: { flex: 1 },
});

import * as Crypto from 'expo-crypto';
import { useNetworkState } from 'expo-network';
import { useState } from 'react';
import { ActivityIndicator, Alert, Pressable, StyleSheet, View } from 'react-native';

import type { PassengerAction, PassengerActionBody } from '@/api/endpoints/passengers';
import type { PassengerStatus, TripDetail, TripPassenger } from '@/api/types';
import { useAuth } from '@/auth/store';
import { ThemedText } from '@/components/themed-text';
import { Card, StatusBadge } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatTimestamp } from '@/lib/format';
import { currentPosition, LocationError } from '@/lib/location';
import { dhakaTimestamp } from '@/lib/time';
import { enqueuePassengerAction, RESULT_STATUS, usePassengerQueue, type QueuedAction } from '@/queue/passenger-queue';

export const PASSENGER_STATUS_LABELS: Record<PassengerStatus, string> = {
  pending: 'Waiting',
  boarded: 'On board',
  completed: 'Dropped off',
  no_show: 'No-show',
};

const ACTION_LABELS: Record<PassengerAction, string> = {
  check_in: 'Check in',
  check_out: 'Check out',
  no_show: 'No-show',
};

/**
 * Who rides, where they get on and off, and whether they have boarded.
 * While the trip is in progress the driver (or staff) gets Check in /
 * Check out / No-show on every row (`actions.can_record_passengers`), and a
 * passenger gets Check in / Check out on their own row (`can_check_in_self`).
 */
export function PassengerList({ trip }: { trip: TripDetail }) {
  const theme = useTheme();
  const queued = usePassengerQueue((state) => state.items);

  if (trip.passengers.length === 0) {
    return (
      <Card>
        <ThemedText themeColor="textSecondary">No passengers on this trip.</ThemedText>
      </Card>
    );
  }

  return (
    <Card style={styles.list}>
      {trip.passengers.map((passenger, index) => (
        <View
          key={passenger.id}
          style={[styles.row, index > 0 && { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: theme.border }]}>
          <PassengerRow
            trip={trip}
            passenger={passenger}
            queued={queued.filter((item) => item.tripId === trip.id && item.passengerId === passenger.id)}
          />
        </View>
      ))}
    </Card>
  );
}

type RowProps = { trip: TripDetail; passenger: TripPassenger; queued: QueuedAction[] };

function PassengerRow({ trip, passenger, queued }: RowProps) {
  const userId = useAuth((state) => state.user?.id);
  const network = useNetworkState();
  const [locating, setLocating] = useState<PassengerAction | null>(null);

  const isMe = passenger.id === trip.actions.my_passenger_id;
  // Taps not sent yet already count, so the next button is right (check in, then check out)
  const status = queued.reduce<PassengerStatus>((current, item) => RESULT_STATUS[item.action], passenger.status);
  const actions = availableActions(status, trip.actions.can_record_passengers, isMe && trip.actions.can_check_in_self);

  const stops = [passenger.pickup_stop?.name, passenger.dropoff_stop?.name].filter(Boolean).join(' → ');
  const times = [
    passenger.boarded_at ? `On board ${formatTimestamp(passenger.boarded_at, trip.scheduled_date)}` : null,
    passenger.dropped_at ? `Dropped off ${formatTimestamp(passenger.dropped_at, trip.scheduled_date)}` : null,
  ].filter(Boolean);
  const name = passenger.user?.name ?? 'Passenger';

  const record = async (action: PassengerAction) => {
    if (userId === undefined) return;

    const key = Crypto.randomUUID();
    // The moment of the tap, kept if the action has to wait for a connection
    const body: PassengerActionBody = { idempotency_key: key, event_time: dhakaTimestamp() };

    if (action !== 'no_show') {
      setLocating(action);
      try {
        const position = await currentPosition();
        body.latitude = position.latitude;
        body.longitude = position.longitude;
        if (position.accuracy !== null) body.gps_accuracy_meters = Math.round(position.accuracy);
      } catch (error) {
        Alert.alert('Location needed', error instanceof LocationError ? error.message : "Couldn't read your location.");
        return;
      } finally {
        setLocating(null);
      }
    }

    enqueuePassengerAction({
      key,
      userId,
      tripId: trip.id,
      passengerId: passenger.id,
      passengerName: name,
      action,
      body,
    });
  };

  const onPress = (action: PassengerAction) => {
    if (action === 'no_show') {
      Alert.alert('Mark as no-show?', `${name} didn't come for this trip.`, [
        { text: 'Cancel', style: 'cancel' },
        { text: 'No-show', style: 'destructive', onPress: () => void record(action) },
      ]);
      return;
    }
    void record(action);
  };

  return (
    <>
      <View style={styles.header}>
        <View style={styles.name}>
          <ThemedText type="smallBold">
            {name}
            {isMe ? ' (you)' : ''}
          </ThemedText>
          {passenger.user?.employee_id ? (
            <ThemedText type="small" themeColor="textSecondary">
              {passenger.user.employee_id}
            </ThemedText>
          ) : null}
        </View>
        <StatusBadge status={status} label={PASSENGER_STATUS_LABELS[status] ?? status} />
      </View>
      {stops ? <ThemedText type="small">{stops}</ThemedText> : null}
      {queued.length > 0 ? (
        <ThemedText type="small" themeColor="textSecondary">
          {network.isConnected === false ? '⏳ Waiting for connection. It will be sent automatically.' : '⏳ Saving…'}
        </ThemedText>
      ) : times.length > 0 ? (
        <ThemedText type="small" themeColor="textSecondary">
          {times.join(' · ')}
        </ThemedText>
      ) : null}
      {actions.length > 0 ? (
        <View style={styles.actions}>
          {actions.map((action) => (
            <RowButton
              key={action}
              title={ACTION_LABELS[action]}
              tone={action === 'no_show' ? 'danger' : 'primary'}
              busy={locating === action}
              disabled={locating !== null}
              onPress={() => onPress(action)}
            />
          ))}
        </View>
      ) : null}
    </>
  );
}

/**
 * The buttons for a passenger's (possibly not yet synced) status. Mirrors
 * PassengerAttendanceService: check-in from waiting or no-show, check-out
 * once on board; no-show only for the driver or staff.
 */
function availableActions(status: PassengerStatus, canRecord: boolean, canSelf: boolean): PassengerAction[] {
  if (!canRecord && !canSelf) return [];
  if (status === 'pending') return canRecord ? ['check_in', 'no_show'] : ['check_in'];
  if (status === 'no_show') return ['check_in'];
  if (status === 'boarded') return ['check_out'];

  return [];
}

type RowButtonProps = {
  title: string;
  tone: 'primary' | 'danger';
  busy: boolean;
  disabled: boolean;
  onPress: () => void;
};

/** A compact button for the passenger rows (the big Button is for screens) */
function RowButton({ title, tone, busy, disabled, onPress }: RowButtonProps) {
  const theme = useTheme();
  const color = tone === 'danger' ? theme.danger : theme.primary;

  return (
    <Pressable
      accessibilityRole="button"
      accessibilityState={{ disabled, busy }}
      disabled={disabled}
      onPress={onPress}
      style={({ pressed }) => [
        styles.rowButton,
        { borderColor: color, opacity: disabled && !busy ? 0.5 : pressed ? 0.7 : 1 },
      ]}>
      {busy ? (
        <ActivityIndicator color={color} />
      ) : (
        <ThemedText type="smallBold" style={{ color }}>
          {title}
        </ThemedText>
      )}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  list: { gap: 0, paddingVertical: Spacing.one },
  row: { paddingVertical: Spacing.two, gap: Spacing.half },
  header: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: Spacing.two },
  name: { flex: 1 },
  actions: { flexDirection: 'row', gap: Spacing.two, marginTop: Spacing.one },
  rowButton: {
    minHeight: 40,
    minWidth: 96,
    paddingHorizontal: Spacing.three,
    borderWidth: 1.5,
    borderRadius: Spacing.two,
    alignItems: 'center',
    justifyContent: 'center',
  },
});

import { Link } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';

import type { Trip } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Card, StatusBadge } from '@/components/ui';
import { formatDate, formatTimeRange, humanize } from '@/lib/format';
import { dhakaTimestamp } from '@/lib/time';

/** "Requested by Lisa · Finance · 4 passengers": what an approver needs to know */
function requestLine(trip: Trip): string {
  const passengers =
    trip.passenger_count === undefined ? null : trip.passenger_count === 1 ? '1 passenger' : `${trip.passenger_count} passengers`;

  return [trip.requester ? `Requested by ${trip.requester.name}` : null, trip.department?.name, passengers]
    .filter(Boolean)
    .join(' · ');
}

/**
 * One trip in a list: number, status, when, where, vehicle and driver. Tap
 * to open it. `forApproval` shows who asked for it instead of the vehicle,
 * which a pending trip doesn't have yet, and instead of the status (always
 * pending there) warns when the date has already passed.
 */
export function TripCard({ trip, forApproval = false }: { trip: Trip; forApproval?: boolean }) {
  const route = [trip.start_location, trip.end_location].filter(Boolean).join(' → ');
  const datePassed = forApproval && !!trip.scheduled_date && trip.scheduled_date < dhakaTimestamp().slice(0, 10);

  return (
    <Link href={{ pathname: '/trips/[id]', params: { id: trip.id } }} asChild>
      <Pressable style={({ pressed }) => ({ opacity: pressed ? 0.7 : 1 })}>
        <Card>
          <View style={styles.header}>
            <ThemedText type="smallBold">{trip.trip_number}</ThemedText>
            {forApproval ? (
              datePassed ? <StatusBadge status="rejected" label="Date passed" /> : null
            ) : (
              <StatusBadge status={trip.status} label={humanize(trip.status)} />
            )}
          </View>
          <ThemedText>
            {formatDate(trip.scheduled_date)} · {formatTimeRange(trip.scheduled_start_time, trip.scheduled_end_time)}
          </ThemedText>
          {trip.trip_type ? (
            <ThemedText type="small" themeColor="textSecondary">
              {humanize(trip.trip_type)}
            </ThemedText>
          ) : null}
          {route ? <ThemedText type="small">{route}</ThemedText> : null}
          <ThemedText type="small" themeColor="textSecondary">
            {forApproval
              ? requestLine(trip)
              : trip.vehicle
                ? `${trip.vehicle.registration_number} · ${trip.driver?.name ?? 'No driver'}`
                : 'Vehicle not assigned yet'}
          </ThemedText>
        </Card>
      </Pressable>
    </Link>
  );
}

const styles = StyleSheet.create({
  header: {
    flexDirection: 'row',
    justifyContent: 'space-between',
    alignItems: 'center',
    gap: 8,
  },
});

import { Link } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';

import type { Trip } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Card, StatusBadge } from '@/components/ui';
import { formatDate, formatTimeRange, humanize } from '@/lib/format';

/** One trip in a list: number, status, when, where, vehicle and driver. Tap to open it. */
export function TripCard({ trip }: { trip: Trip }) {
  const route = [trip.start_location, trip.end_location].filter(Boolean).join(' → ');

  return (
    <Link href={{ pathname: '/trips/[id]', params: { id: trip.id } }} asChild>
      <Pressable style={({ pressed }) => ({ opacity: pressed ? 0.7 : 1 })}>
        <Card>
          <View style={styles.header}>
            <ThemedText type="smallBold">{trip.trip_number}</ThemedText>
            <StatusBadge status={trip.status} label={humanize(trip.status)} />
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
            {trip.vehicle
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

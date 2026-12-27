import { useQuery } from '@tanstack/react-query';
import { router, Stack, useLocalSearchParams } from 'expo-router';
import { useCallback, useState } from 'react';
import { RefreshControl, ScrollView, StyleSheet, View } from 'react-native';

import { ApiError } from '@/api/client';
import { getTrip, tripQueryKey } from '@/api/endpoints/trips';
import type { TripDetail } from '@/api/types';
import { useCan } from '@/auth/can';
import { PassengerList } from '@/components/passenger-list';
import { SuccessBanner } from '@/components/success-banner';
import { SyncFailures } from '@/components/sync-failures';
import { TripActions } from '@/components/trip-actions';
import { VehicleLocationCard } from '@/components/vehicle-map';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Card, Loading, Message, StatusBadge } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatDate, formatTimeRange, formatTimestamp, humanize } from '@/lib/format';
import { dhakaTimestamp } from '@/lib/time';

/**
 * One trip: when and where, the buttons this user may press (start,
 * complete; from `trip.actions`), vehicle and driver, details, and the
 * passengers with check-in / check-out / no-show while it is in progress,
 * and where the vehicle is (for the people on the trip, once it started).
 */
export default function TripScreen() {
  const { id, notice: arrivedWith } = useLocalSearchParams<{ id: string; notice?: string }>();
  const theme = useTheme();
  const query = useQuery({ queryKey: tripQueryKey(id), queryFn: () => getTrip(id) });
  const trip = query.data;
  // Only a pull shows the spinner, not reloads in the background
  const [pulling, setPulling] = useState(false);
  const pull = async () => {
    setPulling(true);
    await query.refetch();
    setPulling(false);
  };
  // The confirmation after start / complete (or a new request); the id restarts the banner for a new one
  const [notice, setNotice] = useState<{ id: number; message: string } | null>(() =>
    arrivedWith === 'requested' ? { id: 0, message: 'Trip requested. It is waiting for approval.' } : null,
  );
  const hideNotice = useCallback(() => setNotice(null), []);

  if (!trip) {
    const notFound = query.error instanceof ApiError && query.error.status === 404;

    return (
      <ThemedView style={styles.container}>
        <Stack.Screen options={{ title: 'Trip' }} />
        {query.isError ? (
          <Message
            tone="error"
            text={notFound ? "This trip doesn't exist or you can't see it." : query.error.message}
            onRetry={notFound ? undefined : () => void query.refetch()}
          />
        ) : (
          <Loading />
        )}
      </ThemedView>
    );
  }

  const recording = trip.actions.can_record_passengers || trip.actions.can_check_in_self;

  return (
    <ThemedView style={styles.container}>
      <Stack.Screen options={{ title: trip.trip_number }} />
      <ScrollView
        contentInsetAdjustmentBehavior="automatic"
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl refreshing={pulling} onRefresh={() => void pull()} tintColor={theme.primary} />
        }>
        <Summary trip={trip} />
        <TripActions trip={trip} onSuccess={(message) => setNotice({ id: Date.now(), message })} />
        <SyncFailures tripId={trip.id} />
        {trip.actions.can_track_vehicle ? <VehicleLocationCard tripId={trip.id} /> : null}
        {/* While passengers are being checked in, they come first */}
        {recording ? <Passengers trip={trip} /> : null}
        <VehicleCard trip={trip} />
        <Details trip={trip} />
        {recording ? null : <Passengers trip={trip} />}
        <ReportProblem trip={trip} />
      </ScrollView>
      {notice ? <SuccessBanner key={notice.id} message={notice.message} onHide={hideNotice} /> : null}
    </ThemedView>
  );
}

/** Trips a complaint can be filed about: started or done, in the last 60 days (ComplaintController) */
const COMPLAINT_DAYS = 60;

/** "Report a problem or give feedback", opening the form with this trip chosen */
function ReportProblem({ trip }: { trip: TripDetail }) {
  const can = useCan();
  const today = dhakaTimestamp().slice(0, 10);
  const earliest = new Date(Date.parse(today) - COMPLAINT_DAYS * 86_400_000).toISOString().slice(0, 10);
  const date = trip.scheduled_date ?? '';
  const eligible = ['in_progress', 'completed'].includes(trip.status) && date >= earliest && date <= today;

  if (!can('create-complaints') || !eligible) return null;

  return (
    <Button
      title="Report a problem or give feedback"
      variant="secondary"
      onPress={() => router.push({ pathname: '/complaints/new', params: { trip: String(trip.id) } })}
    />
  );
}

function Passengers({ trip }: { trip: TripDetail }) {
  const onBoard = trip.passengers.filter((passenger) => passenger.status === 'boarded').length;

  return (
    <>
      <ThemedText type="smallBold" style={styles.sectionTitle}>
        Passengers ({trip.passengers.length}){onBoard > 0 ? ` · ${onBoard} on board` : ''}
      </ThemedText>
      <PassengerList trip={trip} />
    </>
  );
}

/** Status, when, and from where to where */
function Summary({ trip }: { trip: TripDetail }) {
  const route = [trip.start_location, trip.end_location].filter(Boolean).join(' → ');

  return (
    <Card>
      <View style={styles.row}>
        <StatusBadge status={trip.status} label={humanize(trip.status)} />
        {trip.trip_type ? (
          <ThemedText type="small" themeColor="textSecondary">
            {humanize(trip.trip_type)}
          </ThemedText>
        ) : null}
      </View>
      <ThemedText type="smallBold">{formatDate(trip.scheduled_date)}</ThemedText>
      <ThemedText>{formatTimeRange(trip.scheduled_start_time, trip.scheduled_end_time) || 'No time set'}</ThemedText>
      {route ? <ThemedText>{route}</ThemedText> : null}
      {trip.actual_start_time ? (
        <ThemedText type="small" themeColor="textSecondary">
          Started {formatTimestamp(trip.actual_start_time, trip.scheduled_date)}
          {trip.actual_end_time ? ` · Finished ${formatTimestamp(trip.actual_end_time, trip.scheduled_date)}` : ''}
        </ThemedText>
      ) : null}
      {trip.rejection_reason ? (
        <ThemedText type="small">
          <ThemedText type="smallBold">Reason for rejection: </ThemedText>
          {trip.rejection_reason}
        </ThemedText>
      ) : null}
    </Card>
  );
}

function VehicleCard({ trip }: { trip: TripDetail }) {
  return (
    <Card>
      <ThemedText type="smallBold">Vehicle</ThemedText>
      {trip.vehicle ? (
        <>
          <ThemedText>
            {trip.vehicle.registration_number}
            {trip.vehicle.name ? ` · ${trip.vehicle.name}` : ''}
          </ThemedText>
          <ThemedText type="small" themeColor="textSecondary">
            Driver: {trip.driver?.name ?? 'Not assigned'}
          </ThemedText>
        </>
      ) : (
        <ThemedText themeColor="textSecondary">Not assigned yet. Logistics will assign one.</ThemedText>
      )}
    </Card>
  );
}

/** The rest, only the rows that have a value */
function Details({ trip }: { trip: TripDetail }) {
  const odometer = [trip.odometer_start, trip.odometer_end].filter((value) => value !== null).map(formatKm);
  const candidates: [string, string | null | undefined][] = [
    ['Route', trip.route?.name],
    ['Department', trip.department?.name],
    ['Requested by', trip.requester?.name],
    ['Schedule', humanize(trip.schedule_type)],
    ['Odometer', odometer.length ? `${odometer.join(' → ')} km` : null],
    ['Notes', trip.description],
  ];
  const rows = candidates.filter((row): row is [string, string] => Boolean(row[1]));

  if (rows.length === 0) return null;

  return (
    <Card>
      {rows.map(([label, value]) => (
        <View key={label} style={styles.detail}>
          <ThemedText type="small" themeColor="textSecondary" style={styles.detailLabel}>
            {label}
          </ThemedText>
          <ThemedText type="small" style={styles.detailValue}>
            {value}
          </ThemedText>
        </View>
      ))}
    </Card>
  );
}

/** "12345.00" → "12,345" */
function formatKm(value: string): string {
  const number = Number(value);

  return Number.isFinite(number) ? number.toLocaleString('en-US', { maximumFractionDigits: 1 }) : value;
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three },
  row: { flexDirection: 'row', alignItems: 'center', justifyContent: 'space-between', gap: Spacing.two },
  sectionTitle: { marginTop: Spacing.two },
  detail: { flexDirection: 'row', gap: Spacing.three },
  detailLabel: { width: 110 },
  detailValue: { flex: 1 },
});

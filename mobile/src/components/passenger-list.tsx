import { StyleSheet, View } from 'react-native';

import type { PassengerStatus, TripPassenger } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Card, StatusBadge } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatTimestamp } from '@/lib/format';

export const PASSENGER_STATUS_LABELS: Record<PassengerStatus, string> = {
  pending: 'Waiting',
  boarded: 'On board',
  completed: 'Dropped off',
  no_show: 'No-show',
};

type Props = {
  passengers: TripPassenger[];
  /** The user's own passenger row (actions.my_passenger_id), marked "You" */
  myPassengerId: number | null;
  /** The trip's date: times on that day show without the date */
  tripDate: string | null;
};

/** Who rides, where they get on and off, and whether they have boarded */
export function PassengerList({ passengers, myPassengerId, tripDate }: Props) {
  const theme = useTheme();

  if (passengers.length === 0) {
    return (
      <Card>
        <ThemedText themeColor="textSecondary">No passengers on this trip.</ThemedText>
      </Card>
    );
  }

  return (
    <Card style={styles.list}>
      {passengers.map((passenger, index) => (
        <View
          key={passenger.id}
          style={[styles.row, index > 0 && { borderTopWidth: StyleSheet.hairlineWidth, borderTopColor: theme.border }]}>
          <PassengerRow passenger={passenger} isMe={passenger.id === myPassengerId} tripDate={tripDate} />
        </View>
      ))}
    </Card>
  );
}

function PassengerRow({ passenger, isMe, tripDate }: { passenger: TripPassenger; isMe: boolean; tripDate: string | null }) {
  const stops = [passenger.pickup_stop?.name, passenger.dropoff_stop?.name].filter(Boolean).join(' → ');
  const times = [
    passenger.boarded_at ? `On board ${formatTimestamp(passenger.boarded_at, tripDate)}` : null,
    passenger.dropped_at ? `Dropped off ${formatTimestamp(passenger.dropped_at, tripDate)}` : null,
  ].filter(Boolean);

  return (
    <>
      <View style={styles.header}>
        <View style={styles.name}>
          <ThemedText type="smallBold">
            {passenger.user?.name ?? 'Unknown passenger'}
            {isMe ? ' (you)' : ''}
          </ThemedText>
          {passenger.user?.employee_id ? (
            <ThemedText type="small" themeColor="textSecondary">
              {passenger.user.employee_id}
            </ThemedText>
          ) : null}
        </View>
        <StatusBadge status={passenger.status} label={PASSENGER_STATUS_LABELS[passenger.status] ?? passenger.status} />
      </View>
      {stops ? <ThemedText type="small">{stops}</ThemedText> : null}
      {times.length > 0 ? (
        <ThemedText type="small" themeColor="textSecondary">
          {times.join(' · ')}
        </ThemedText>
      ) : null}
    </>
  );
}

const styles = StyleSheet.create({
  list: { gap: 0, paddingVertical: Spacing.one },
  row: { paddingVertical: Spacing.two, gap: Spacing.half },
  header: { flexDirection: 'row', alignItems: 'flex-start', justifyContent: 'space-between', gap: Spacing.two },
  name: { flex: 1 },
});

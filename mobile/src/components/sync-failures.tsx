import { StyleSheet, View } from 'react-native';

import type { PassengerAction } from '@/api/endpoints/passengers';
import { ThemedText } from '@/components/themed-text';
import { Button, Card } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { dismissFailed, usePassengerQueue } from '@/queue/passenger-queue';

const ACTION_NAMES: Record<PassengerAction, string> = {
  check_in: 'check-in',
  check_out: 'check-out',
  no_show: 'no-show',
};

/**
 * Passenger actions on this trip that the server refused (already checked
 * in by someone else, not allowed, ...), with its reason. They stay until
 * the user taps OK, so a refusal that comes back while the phone was in a
 * pocket isn't missed.
 */
export function SyncFailures({ tripId }: { tripId: number }) {
  const theme = useTheme();
  const failed = usePassengerQueue((state) => state.failed).filter((item) => item.tripId === tripId);

  if (failed.length === 0) return null;

  return (
    <Card style={{ borderWidth: 1, borderColor: theme.danger }}>
      {failed.map((item) => (
        <View key={item.key} style={styles.item}>
          <ThemedText type="smallBold" style={{ color: theme.danger }}>
            {`Couldn't save ${item.passengerName}'s ${ACTION_NAMES[item.action]}`}
          </ThemedText>
          <ThemedText type="small">{item.message}</ThemedText>
          <Button title="OK" variant="secondary" onPress={() => dismissFailed(item.key)} />
        </View>
      ))}
    </Card>
  );
}

const styles = StyleSheet.create({
  item: { gap: Spacing.one },
});

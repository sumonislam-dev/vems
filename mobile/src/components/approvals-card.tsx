import { useQuery } from '@tanstack/react-query';
import { router } from 'expo-router';
import { StyleSheet, View } from 'react-native';

import { approvalsKey, listApprovals } from '@/api/endpoints/trips';
import { ThemedText } from '@/components/themed-text';
import { TripCard } from '@/components/trip-card';
import { Button, Card, Loading, Message } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

const PREVIEW = 3;

/** For approvers: on Home, the first few trips waiting for their decision and how many there are */
export function ApprovalsCard() {
  const theme = useTheme();
  const query = useQuery({
    queryKey: [...approvalsKey, 'preview'],
    queryFn: () => listApprovals(1, PREVIEW),
  });
  const total = query.data?.meta.total ?? 0;

  return (
    <View style={styles.section}>
      <View style={styles.header}>
        <ThemedText type="smallBold">Awaiting your approval</ThemedText>
        {total > 0 ? (
          <View style={[styles.count, { backgroundColor: theme.primary }]}>
            <ThemedText type="smallBold" style={{ color: theme.onPrimary }}>
              {total}
            </ThemedText>
          </View>
        ) : null}
      </View>

      {query.isPending ? (
        <Loading />
      ) : query.isError ? (
        <Message tone="error" text={query.error.message} onRetry={() => void query.refetch()} />
      ) : total === 0 ? (
        <Card>
          <ThemedText themeColor="textSecondary">No trip requests are waiting for you.</ThemedText>
        </Card>
      ) : (
        <>
          {query.data.data.map((trip) => (
            <TripCard key={trip.id} trip={trip} forApproval />
          ))}
          {total > PREVIEW ? (
            <Button title={`See all ${total}`} variant="secondary" onPress={() => router.push('/approvals')} />
          ) : null}
        </>
      )}
    </View>
  );
}

const styles = StyleSheet.create({
  section: { gap: Spacing.two, marginTop: Spacing.two },
  header: { flexDirection: 'row', alignItems: 'center', gap: Spacing.two },
  count: { minWidth: 22, paddingHorizontal: Spacing.two, borderRadius: 11, alignItems: 'center' },
});

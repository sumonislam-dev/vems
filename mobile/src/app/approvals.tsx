import { useInfiniteQuery } from '@tanstack/react-query';
import { FlatList, RefreshControl, StyleSheet } from 'react-native';

import { approvalsKey, listApprovals } from '@/api/endpoints/trips';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { TripCard } from '@/components/trip-card';
import { Loading, Message } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

/**
 * Every trip request waiting for this user's decision, soonest first.
 * Open one to approve or reject it.
 */
export default function ApprovalsScreen() {
  const theme = useTheme();
  const query = useInfiniteQuery({
    queryKey: approvalsKey,
    queryFn: ({ pageParam }) => listApprovals(pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });
  const trips = query.data?.pages.flatMap((page) => page.data) ?? [];

  return (
    <ThemedView style={styles.fill}>
      <FlatList
        data={trips}
        keyExtractor={(trip) => String(trip.id)}
        renderItem={({ item }) => <TripCard trip={item} forApproval />}
        contentContainerStyle={styles.content}
        ListHeaderComponent={
          <ThemedText themeColor="textSecondary">Open a request to approve or reject it.</ThemedText>
        }
        ListEmptyComponent={
          query.isPending ? (
            <Loading />
          ) : query.isError ? (
            <Message tone="error" text={query.error.message} onRetry={() => void query.refetch()} />
          ) : (
            <Message text="No trip requests are waiting for you." />
          )
        }
        ListFooterComponent={query.isFetchingNextPage ? <Loading /> : undefined}
        onEndReached={() => {
          if (query.hasNextPage && !query.isFetchingNextPage) void query.fetchNextPage();
        }}
        onEndReachedThreshold={0.5}
        refreshControl={
          <RefreshControl
            refreshing={query.isRefetching && !query.isFetchingNextPage}
            onRefresh={() => void query.refetch()}
            tintColor={theme.primary}
          />
        }
      />
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three },
});

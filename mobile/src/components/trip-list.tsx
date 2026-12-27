import { useInfiniteQuery } from '@tanstack/react-query';
import type { ReactElement } from 'react';
import { FlatList, RefreshControl, StyleSheet } from 'react-native';

import { listTrips, type TripScope } from '@/api/endpoints/trips';
import { TripCard } from '@/components/trip-card';
import { Loading, Message } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

const EMPTY_TEXT: Record<TripScope, string> = {
  today: 'No trips today.',
  upcoming: 'No upcoming trips.',
  history: 'No past trips yet.',
};

type Props = {
  scope: TripScope;
  header?: ReactElement;
  /** Also called on pull to refresh, to reload what the header shows */
  onRefresh?: () => void;
};

/** Trips of one scope, newest page loaded as the user scrolls; pull to refresh */
export function TripList({ scope, header, onRefresh }: Props) {
  const theme = useTheme();
  const query = useInfiniteQuery({
    queryKey: ['trips', scope],
    queryFn: ({ pageParam }) => listTrips(scope, pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });

  const trips = query.data?.pages.flatMap((page) => page.data) ?? [];

  return (
    <FlatList
      data={trips}
      keyExtractor={(trip) => String(trip.id)}
      renderItem={({ item }) => <TripCard trip={item} />}
      contentContainerStyle={styles.content}
      ListHeaderComponent={header}
      ListEmptyComponent={
        query.isPending ? (
          <Loading />
        ) : query.isError ? (
          <Message tone="error" text={query.error.message} onRetry={() => void query.refetch()} />
        ) : (
          <Message text={EMPTY_TEXT[scope]} />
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
          onRefresh={() => {
            onRefresh?.();
            void query.refetch();
          }}
          tintColor={theme.primary}
        />
      }
    />
  );
}

const styles = StyleSheet.create({
  content: { padding: Spacing.three, gap: Spacing.three },
});

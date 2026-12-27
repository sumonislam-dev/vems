import { useInfiniteQuery } from '@tanstack/react-query';
import { router } from 'expo-router';
import { FlatList, RefreshControl, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { complaintsKey, listComplaints } from '@/api/endpoints/complaints';
import { useCan } from '@/auth/can';
import { ComplaintCard } from '@/components/complaint-card';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Loading, Message } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

/**
 * Complaints and feedback: the user's own, newest first, to follow what
 * happened to them (staff with view-complaints see everyone's). Filing a
 * new one is at the top. Handling them stays on the website.
 */
export default function ComplaintsScreen() {
  const theme = useTheme();
  const can = useCan();
  const seesAll = can('view-complaints');
  const query = useInfiniteQuery({
    queryKey: complaintsKey,
    queryFn: ({ pageParam }) => listComplaints(pageParam),
    initialPageParam: 1,
    getNextPageParam: (last) => (last.meta.current_page < last.meta.last_page ? last.meta.current_page + 1 : undefined),
  });
  const complaints = query.data?.pages.flatMap((page) => page.data) ?? [];

  const header = (
    <View style={styles.header}>
      <ThemedText type="subtitle">{seesAll ? 'Complaints' : 'My complaints'}</ThemedText>
      <ThemedText themeColor="textSecondary">
        {seesAll
          ? 'Complaints and feedback about trips. Handle them on the website.'
          : 'Complaints and feedback you sent about your trips, and what happened to them.'}
      </ThemedText>
      {can('create-complaints') ? (
        <Button title="Report a problem or give feedback" onPress={() => router.push('/complaints/new')} />
      ) : null}
    </View>
  );

  return (
    <ThemedView style={styles.fill}>
      <SafeAreaView style={styles.fill} edges={['top']}>
        <FlatList
          data={complaints}
          keyExtractor={(complaint) => String(complaint.id)}
          renderItem={({ item }) => <ComplaintCard complaint={item} />}
          contentContainerStyle={styles.content}
          ListHeaderComponent={header}
          ListEmptyComponent={
            query.isPending ? (
              <Loading />
            ) : query.isError ? (
              <Message tone="error" text={query.error.message} onRetry={() => void query.refetch()} />
            ) : (
              <Message text={seesAll ? 'No complaints yet.' : "You haven't sent any complaints or feedback."} />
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
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three },
  header: { gap: Spacing.two },
});

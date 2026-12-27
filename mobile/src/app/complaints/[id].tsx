import { useQuery } from '@tanstack/react-query';
import { Link, Stack, useLocalSearchParams } from 'expo-router';
import { useCallback, useState, type ReactNode } from 'react';
import { Pressable, RefreshControl, ScrollView, StyleSheet, View } from 'react-native';

import { ApiError } from '@/api/client';
import { complaintKey, getComplaint } from '@/api/endpoints/complaints';
import type { Complaint } from '@/api/types';
import { COMPLAINT_STATUS_LABELS, complaintKind } from '@/components/complaint-card';
import { SuccessBanner } from '@/components/success-banner';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Card, Loading, Message, StatusBadge } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatDate, formatTimestamp } from '@/lib/format';

/** What each status means for the person who sent it */
const STATUS_HELP: Record<Complaint['status'], string> = {
  open: 'Sent. The transport team will look at it.',
  in_review: 'The transport team is looking into it.',
  resolved: 'The transport team has dealt with it.',
  closed: 'Closed.',
};

/**
 * One complaint or feedback: its status and what it means, what was sent,
 * the trip, and the team's answer once it is resolved. Read-only: staff
 * handle complaints on the website.
 */
export default function ComplaintScreen() {
  const { id, notice } = useLocalSearchParams<{ id: string; notice?: string }>();
  const theme = useTheme();
  const query = useQuery({ queryKey: complaintKey(id), queryFn: () => getComplaint(id) });
  const complaint = query.data;
  const [pulling, setPulling] = useState(false);
  const [banner, setBanner] = useState(notice === 'filed');
  const hideBanner = useCallback(() => setBanner(false), []);

  if (!complaint) {
    const denied = query.error instanceof ApiError && [403, 404].includes(query.error.status);

    return (
      <ThemedView style={styles.fill}>
        <Stack.Screen options={{ title: 'Complaint' }} />
        {query.isError ? (
          <Message
            tone="error"
            text={denied ? "This complaint doesn't exist or you can't see it." : query.error.message}
            onRetry={denied ? undefined : () => void query.refetch()}
          />
        ) : (
          <Loading />
        )}
      </ThemedView>
    );
  }

  const isComplaint = complaint.type === 'complaint';
  const author = complaint.is_mine
    ? complaint.is_anonymous
      ? 'You (your name is hidden from staff)'
      : 'You'
    : complaint.is_anonymous || !complaint.submitter
      ? 'Anonymous'
      : complaint.submitter.name;

  return (
    <ThemedView style={styles.fill}>
      <Stack.Screen options={{ title: isComplaint ? 'Complaint' : 'Feedback' }} />
      <ScrollView
        contentInsetAdjustmentBehavior="automatic"
        contentContainerStyle={styles.content}
        refreshControl={
          <RefreshControl
            refreshing={pulling}
            onRefresh={async () => {
              setPulling(true);
              await query.refetch();
              setPulling(false);
            }}
            tintColor={theme.primary}
          />
        }>
        <Card>
          <View style={styles.header}>
            <ThemedText type="small" themeColor="textSecondary">
              {complaintKind(complaint)}
            </ThemedText>
            <StatusBadge status={complaint.status} label={COMPLAINT_STATUS_LABELS[complaint.status]} />
          </View>
          <ThemedText type="subtitle" style={styles.subject}>
            {complaint.subject}
          </ThemedText>
          <ThemedText type="small" themeColor="textSecondary">
            {STATUS_HELP[complaint.status]}
          </ThemedText>
        </Card>

        {complaint.resolution_notes ? (
          <Card style={{ borderWidth: 1, borderColor: theme.success }}>
            <ThemedText type="smallBold">The transport team&apos;s answer</ThemedText>
            <ThemedText>{complaint.resolution_notes}</ThemedText>
            <ThemedText type="small" themeColor="textSecondary">
              {[complaint.resolver?.name, complaint.resolved_at ? formatTimestamp(complaint.resolved_at) : null]
                .filter(Boolean)
                .join(' · ')}
            </ThemedText>
          </Card>
        ) : null}

        <Card>
          <ThemedText type="smallBold">What was sent</ThemedText>
          <ThemedText>{complaint.description}</ThemedText>
          {complaint.driver_rating || complaint.vehicle_rating ? (
            <View style={styles.ratings}>
              {complaint.driver_rating ? <Rating label="Driver" value={complaint.driver_rating} /> : null}
              {complaint.vehicle_rating ? <Rating label="Vehicle" value={complaint.vehicle_rating} /> : null}
            </View>
          ) : null}
        </Card>

        <Card>
          <Row label="Trip">
            {complaint.trip ? (
              <Link href={{ pathname: '/trips/[id]', params: { id: complaint.trip.id } }} asChild>
                <Pressable accessibilityRole="link">
                  <ThemedText style={{ color: theme.primary }}>
                    {complaint.trip.trip_number}
                    {complaint.trip.scheduled_date ? ` · ${formatDate(complaint.trip.scheduled_date)}` : ''}
                  </ThemedText>
                </Pressable>
              </Link>
            ) : (
              <ThemedText>—</ThemedText>
            )}
          </Row>
          <Row label="Sent by">
            <ThemedText>{author}</ThemedText>
          </Row>
          <Row label="Sent">
            <ThemedText>{formatTimestamp(complaint.created_at)}</ThemedText>
          </Row>
          {complaint.assignee ? (
            <Row label="Handled by">
              <ThemedText>{complaint.assignee.name}</ThemedText>
            </Row>
          ) : null}
        </Card>
      </ScrollView>
      {banner ? (
        <SuccessBanner
          message={isComplaint ? 'Thank you. Your complaint was sent.' : 'Thank you for your feedback.'}
          onHide={hideBanner}
        />
      ) : null}
    </ThemedView>
  );
}

function Row({ label, children }: { label: string; children: ReactNode }) {
  return (
    <View style={styles.row}>
      <ThemedText type="small" themeColor="textSecondary" style={styles.rowLabel}>
        {label}
      </ThemedText>
      <View style={styles.rowValue}>{children}</View>
    </View>
  );
}

function Rating({ label, value }: { label: string; value: number }) {
  return (
    <ThemedText type="small" accessibilityLabel={`${label}: ${value} out of 5`}>
      {label} <ThemedText style={styles.ratingStars}>{'★'.repeat(value)}</ThemedText>
      {'☆'.repeat(5 - value)}
    </ThemedText>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three },
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'center', gap: Spacing.two },
  subject: { fontSize: 22, lineHeight: 28 },
  ratings: { flexDirection: 'row', gap: Spacing.four, marginTop: Spacing.one },
  ratingStars: { color: '#F79009' },
  row: { flexDirection: 'row', gap: Spacing.three },
  rowLabel: { width: 90 },
  rowValue: { flex: 1 },
});

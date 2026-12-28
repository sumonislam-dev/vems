import { Link } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';

import type { Complaint, ComplaintStatus } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Card, StatusBadge } from '@/components/ui';
import { formatDate } from '@/lib/format';

export const COMPLAINT_STATUS_LABELS: Record<ComplaintStatus, string> = {
  open: 'Open',
  in_review: 'In review',
  resolved: 'Resolved',
  closed: 'Closed',
};

/** "Complaint · Driver Behavior", "Feedback · Punctuality" */
export function complaintKind(complaint: Complaint): string {
  return `${complaint.type === 'complaint' ? 'Complaint' : 'Feedback'} · ${complaint.category_label}`;
}

/** Who filed it, for staff looking at other people's entries */
function filedBy(complaint: Complaint): string | null {
  if (complaint.is_mine) return null;
  if (complaint.is_anonymous || !complaint.submitter) return 'Anonymous';

  return complaint.submitter.name;
}

/** One complaint or feedback in a list: subject, status, kind, trip and date. Tap to open it. */
export function ComplaintCard({ complaint }: { complaint: Complaint }) {
  const author = filedBy(complaint);

  return (
    <Link href={{ pathname: '/complaints/[id]', params: { id: complaint.id } }} asChild>
      <Pressable style={({ pressed }) => ({ opacity: pressed ? 0.7 : 1 })}>
        <Card>
          <View style={styles.header}>
            <ThemedText type="smallBold" style={styles.subject} numberOfLines={2}>
              {complaint.subject}
            </ThemedText>
            <StatusBadge status={complaint.status} label={COMPLAINT_STATUS_LABELS[complaint.status]} />
          </View>
          <ThemedText type="small">{complaintKind(complaint)}</ThemedText>
          <ThemedText type="small" themeColor="textSecondary">
            {[complaint.trip?.trip_number, formatDate(complaint.created_at), author ? `by ${author}` : null]
              .filter(Boolean)
              .join(' · ')}
          </ThemedText>
        </Card>
      </Pressable>
    </Link>
  );
}

const styles = StyleSheet.create({
  header: { flexDirection: 'row', justifyContent: 'space-between', alignItems: 'flex-start', gap: 8 },
  subject: { flex: 1 },
});

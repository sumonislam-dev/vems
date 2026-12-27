import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { router, useLocalSearchParams } from 'expo-router';
import { useRef, useState } from 'react';
import {
  KeyboardAvoidingView,
  Platform,
  Pressable,
  ScrollView,
  StyleSheet,
  Switch,
  View,
  type ScrollViewInstance,
} from 'react-native';

import { ApiError } from '@/api/client';
import {
  complaintKey,
  complaintsKey,
  fileComplaint,
  getComplaintOptions,
  type ComplaintInput,
  type ComplaintOptions,
} from '@/api/endpoints/complaints';
import { fieldError, FormError } from '@/components/form-sheet';
import { Chips, Field, SelectField } from '@/components/form-fields';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Card, Loading, Message, TextField } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatDate, humanize } from '@/lib/format';

const FIELDS = ['trip_id', 'type', 'category', 'subject', 'description', 'driver_rating', 'vehicle_rating', 'is_anonymous'];

/**
 * Report a problem with a trip, or give feedback: one of the user's trips
 * from the last 60 days (requested, rode on or drove), the kind, a short
 * subject and the details, optional 1–5 ratings, and whether to hide their
 * name. Opened from the Complaints tab, or from a trip (?trip=ID picks it).
 */
export default function NewComplaintScreen() {
  const query = useQuery({ queryKey: ['complaint-options'], queryFn: getComplaintOptions });

  if (!query.data) {
    return (
      <ThemedView style={styles.fill}>
        {query.isError ? (
          <Message tone="error" text={query.error.message} onRetry={() => void query.refetch()} />
        ) : (
          <Loading />
        )}
      </ThemedView>
    );
  }

  return <ComplaintForm options={query.data} />;
}

function ComplaintForm({ options }: { options: ComplaintOptions }) {
  const theme = useTheme();
  const queryClient = useQueryClient();
  const { trip: tripParam } = useLocalSearchParams<{ trip?: string }>();
  const fromTrip = tripParam ? Number(tripParam) : null;

  const [tripId, setTripId] = useState<number | null>(() =>
    fromTrip && options.trips.some((trip) => trip.id === fromTrip) ? fromTrip : null,
  );
  const [type, setType] = useState('complaint');
  const [category, setCategory] = useState<string | null>(null);
  const [subject, setSubject] = useState('');
  const [description, setDescription] = useState('');
  const [driverRating, setDriverRating] = useState<number | null>(null);
  const [vehicleRating, setVehicleRating] = useState<number | null>(null);
  const [anonymous, setAnonymous] = useState(false);

  const scroll = useRef<ScrollViewInstance>(null);
  const mutation = useMutation({
    mutationFn: (input: ComplaintInput) => fileComplaint(input),
    onSuccess: (complaint) => {
      queryClient.setQueryData(complaintKey(complaint.id), complaint);
      void queryClient.invalidateQueries({ queryKey: complaintsKey });
      router.replace({ pathname: '/complaints/[id]', params: { id: String(complaint.id), notice: 'filed' } });
    },
    onError: (error) => {
      if (error instanceof ApiError && error.status === 422) scroll.current?.scrollTo({ y: 0, animated: true });
    },
  });

  const submit = () =>
    mutation.mutate({
      trip_id: tripId ?? 0,
      type,
      category: category ?? '',
      subject: subject.trim(),
      description: description.trim(),
      driver_rating: driverRating ?? undefined,
      vehicle_rating: vehicleRating ?? undefined,
      is_anonymous: anonymous,
    });

  const error = (field: string) => fieldError(mutation.error, field);
  const hasFieldErrors = FIELDS.some((field) => error(field));

  if (options.trips.length === 0) {
    return (
      <ThemedView style={styles.fill}>
        <Message text="You have no trips from the last 60 days to report on. You can report on trips you requested, rode on or drove." />
      </ThemedView>
    );
  }

  return (
    <ThemedView style={styles.fill}>
      <KeyboardAvoidingView style={styles.fill} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView
          ref={scroll}
          contentInsetAdjustmentBehavior="automatic"
          contentContainerStyle={styles.content}
          keyboardShouldPersistTaps="handled">
          <Card>
            <Field label="Which trip?" error={error('trip_id')}>
              <SelectField
                title="Which trip?"
                placeholder="Choose a trip"
                options={options.trips.map((trip) => ({
                  value: trip.id,
                  label: trip.trip_number,
                  detail: [
                    [formatDate(trip.scheduled_date), trip.scheduled_start_time].filter(Boolean).join(' '),
                    humanize(trip.trip_type),
                    [trip.start_location, trip.end_location].filter(Boolean).join(' → '),
                  ]
                    .filter(Boolean)
                    .join(' · '),
                }))}
                value={tripId}
                onChange={setTripId}
                error={error('trip_id')}
              />
            </Field>
            <Field label="Is this a complaint or feedback?" error={error('type')}>
              <Chips options={options.types} value={type} onChange={setType} />
            </Field>
            <Field label="What is it about?" error={error('category')}>
              <Chips options={options.categories} value={category} onChange={setCategory} />
            </Field>
          </Card>

          <Card>
            <TextField
              label="Subject"
              value={subject}
              onChangeText={setSubject}
              placeholder="In a few words"
              maxLength={255}
              error={error('subject')}
            />
            <TextField
              label="Details"
              value={description}
              onChangeText={setDescription}
              placeholder="What happened, when and where"
              multiline
              style={styles.multiline}
              error={error('description')}
            />
          </Card>

          <Card>
            <ThemedText type="small" themeColor="textSecondary">
              Ratings are optional. Tap a star again to clear it.
            </ThemedText>
            <Field label="Driver" error={error('driver_rating')}>
              <Stars label="driver" value={driverRating} onChange={setDriverRating} />
            </Field>
            <Field label="Vehicle" error={error('vehicle_rating')}>
              <Stars label="vehicle" value={vehicleRating} onChange={setVehicleRating} />
            </Field>
          </Card>

          <Card>
            <View style={styles.switchRow}>
              <View style={styles.switchText}>
                <ThemedText type="smallBold">Hide my name</ThemedText>
                <ThemedText type="small" themeColor="textSecondary">
                  The staff who handle it won&apos;t see who sent it. You can still follow it here.
                </ThemedText>
              </View>
              <Switch
                value={anonymous}
                onValueChange={setAnonymous}
                trackColor={{ true: theme.primary }}
                accessibilityLabel="Hide my name"
              />
            </View>
          </Card>

          {hasFieldErrors ? (
            <ThemedText style={{ color: theme.danger }}>Some details need fixing. They are marked in red above.</ThemedText>
          ) : (
            <FormError error={mutation.error} fields={FIELDS} />
          )}
          <Button title="Send" loading={mutation.isPending} onPress={submit} />
        </ScrollView>
      </KeyboardAvoidingView>
    </ThemedView>
  );
}

/** 1 to 5 stars; tapping the chosen star again clears the rating */
function Stars({ label, value, onChange }: { label: string; value: number | null; onChange: (value: number | null) => void }) {
  const theme = useTheme();

  return (
    <View style={styles.stars}>
      {[1, 2, 3, 4, 5].map((star) => {
        const filled = value !== null && star <= value;
        return (
          <Pressable
            key={star}
            accessibilityRole="button"
            accessibilityLabel={`Rate the ${label} ${star} out of 5`}
            accessibilityState={{ selected: value === star }}
            hitSlop={6}
            onPress={() => onChange(value === star ? null : star)}>
            <ThemedText style={[styles.star, { color: filled ? '#F79009' : theme.border }]}>★</ThemedText>
          </Pressable>
        );
      })}
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three, paddingBottom: Spacing.six },
  multiline: { minHeight: 120, paddingTop: Spacing.two, textAlignVertical: 'top' },
  stars: { flexDirection: 'row', gap: Spacing.two },
  star: { fontSize: 36, lineHeight: 42 },
  switchRow: { flexDirection: 'row', alignItems: 'center', gap: Spacing.three },
  switchText: { flex: 1, gap: 2 },
});

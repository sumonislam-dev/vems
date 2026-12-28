import { useMutation, useQuery, useQueryClient } from '@tanstack/react-query';
import { router } from 'expo-router';
import { useRef, useState } from 'react';
import { KeyboardAvoidingView, Platform, ScrollView, StyleSheet, View, type ScrollViewInstance } from 'react-native';

import { ApiError } from '@/api/client';
import {
  getTripOptions,
  requestTrip,
  tripOptionsKey,
  type Person,
  type TripOptions,
  type TripRequestInput,
} from '@/api/endpoints/trip-request';
import { tripQueryKey } from '@/api/endpoints/trips';
import { useAuth } from '@/auth/store';
import { blankToUndefined, fieldError, FormError } from '@/components/form-sheet';
import { Chips, Field, PickerField, SelectField } from '@/components/form-fields';
import { PassengerPicker } from '@/components/passenger-picker';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { Button, Card, Loading, Message, TextField } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { dhakaTimestamp } from '@/lib/time';

/** Fields shown under their own input; any other error goes above the button */
const FIELDS = [
  'trip_type',
  'priority',
  'department_id',
  'scheduled_date',
  'scheduled_start_time',
  'scheduled_end_time',
  'vehicle_route_id',
  'start_location',
  'end_location',
  'factory_ids',
  'remarks',
  'notes',
];

/**
 * Request a trip: one trip on one date, saved as pending for approval. No
 * vehicle (Logistics assigns one after approval), no date ranges, and
 * headcount by department or logistics only on the website. The server
 * checks everything and its messages are shown under the fields.
 */
export default function NewTripScreen() {
  const query = useQuery({ queryKey: tripOptionsKey, queryFn: getTripOptions, staleTime: 5 * 60_000 });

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

  return <TripRequestForm options={query.data} />;
}

function TripRequestForm({ options }: { options: TripOptions }) {
  const theme = useTheme();
  const queryClient = useQueryClient();
  const user = useAuth((state) => state.user);
  const me: Person | null = user
    ? { id: user.id, name: user.name, employee_id: user.employee_id, department: user.department?.name ?? null }
    : null;

  const [tripType, setTripType] = useState<string | null>(null);
  const [priority, setPriority] = useState('medium');
  const [departmentId, setDepartmentId] = useState<number | null>(options.default_department_id);
  const [date, setDate] = useState(() => dhakaTimestamp().slice(0, 10));
  const [startTime, setStartTime] = useState<string | null>(null);
  const [endTime, setEndTime] = useState<string | null>(null);
  const [routeId, setRouteId] = useState<number | null>(null);
  const [startLocation, setStartLocation] = useState('');
  const [endLocation, setEndLocation] = useState('');
  const [factoryIds, setFactoryIds] = useState<number[]>([]);
  // Most requests are for the requester's own trip
  const [passengers, setPassengers] = useState<Person[]>(me ? [me] : []);
  const [remarks, setRemarks] = useState('');
  const [notes, setNotes] = useState('');

  const scroll = useRef<ScrollViewInstance>(null);
  const mutation = useMutation({
    mutationFn: (input: TripRequestInput) => requestTrip(input),
    // The messages are under the fields, mostly above the button: go back up to them
    onError: (error) => {
      if (error instanceof ApiError && error.status === 422) scroll.current?.scrollTo({ y: 0, animated: true });
    },
    onSuccess: (trip) => {
      queryClient.setQueryData(tripQueryKey(trip.id), trip);
      void queryClient.invalidateQueries({ queryKey: ['trips'] });
      router.replace({ pathname: '/trips/[id]', params: { id: String(trip.id), notice: 'requested' } });
    },
  });

  const submit = () =>
    mutation.mutate({
      trip_type: tripType ?? '',
      priority,
      scheduled_date: date,
      scheduled_start_time: startTime ?? '',
      scheduled_end_time: endTime ?? '',
      department_id: departmentId ?? undefined,
      vehicle_route_id: routeId ?? undefined,
      start_location: blankToUndefined(startLocation),
      end_location: blankToUndefined(endLocation),
      factory_ids: factoryIds.length > 0 ? factoryIds : undefined,
      passengers: passengers.map((person) => ({ user_id: person.id })),
      remarks: blankToUndefined(remarks),
      notes: blankToUndefined(notes),
    });

  const error = (field: string) => fieldError(mutation.error, field);
  // "passengers", or one passenger ("passengers.2.user_id")
  const passengerError =
    mutation.error instanceof ApiError
      ? Object.entries(mutation.error.errors).find(([key]) => key.startsWith('passengers'))?.[1][0]
      : undefined;
  const selectedType = options.trip_types.find((type) => type.value === tripType);
  const hasFieldErrors = Boolean(passengerError) || FIELDS.some((field) => error(field));

  return (
    <ThemedView style={styles.fill}>
      <KeyboardAvoidingView style={styles.fill} behavior={Platform.OS === 'ios' ? 'padding' : undefined}>
        <ScrollView
          ref={scroll}
          contentInsetAdjustmentBehavior="automatic"
          contentContainerStyle={styles.content}
          keyboardShouldPersistTaps="handled">
          <Card>
            <ThemedText type="smallBold" themeColor="textSecondary">
              TRIP
            </ThemedText>
            <Field
              label="Trip type"
              error={error('trip_type')}
              hint={selectedType?.counts_attendance ? 'Checking in on this trip starts your attendance day.' : undefined}>
              <Chips options={options.trip_types} value={tripType} onChange={setTripType} />
            </Field>
            <Field label="Priority" error={error('priority')}>
              <Chips options={options.priorities} value={priority} onChange={setPriority} />
            </Field>
            <Field label="Requesting department" error={error('department_id')}>
              <SelectField
                title="Requesting department"
                placeholder="Choose a department"
                options={options.departments.map((department) => ({ value: department.id, label: department.name }))}
                value={departmentId}
                onChange={setDepartmentId}
                optional
                error={error('department_id')}
              />
            </Field>
          </Card>

          <Card>
            <ThemedText type="smallBold" themeColor="textSecondary">
              WHEN
            </ThemedText>
            <Field label="Date" error={error('scheduled_date')}>
              <PickerField mode="date" value={date} onChange={setDate} error={error('scheduled_date')} />
            </Field>
            <View style={styles.row}>
              <View style={styles.half}>
                <Field label="Start" error={error('scheduled_start_time')}>
                  <PickerField mode="time" value={startTime} onChange={setStartTime} error={error('scheduled_start_time')} />
                </Field>
              </View>
              <View style={styles.half}>
                <Field label="End" error={error('scheduled_end_time')}>
                  <PickerField mode="time" value={endTime} onChange={setEndTime} error={error('scheduled_end_time')} />
                </Field>
              </View>
            </View>
          </Card>

          <Card>
            <ThemedText type="smallBold" themeColor="textSecondary">
              WHERE
            </ThemedText>
            <Field label="Route (optional)" error={error('vehicle_route_id')}>
              <SelectField
                title="Route"
                placeholder="No route"
                options={options.routes.map((route) => ({
                  value: route.id,
                  label: route.name,
                  detail: route.stops.map((stop) => stop.name).join(' → ') || null,
                }))}
                value={routeId}
                onChange={setRouteId}
                optional
                error={error('vehicle_route_id')}
              />
            </Field>
            <TextField
              label="From (optional)"
              value={startLocation}
              onChangeText={setStartLocation}
              placeholder="Start location"
              error={error('start_location')}
            />
            <TextField
              label="To (optional)"
              value={endLocation}
              onChangeText={setEndLocation}
              placeholder="End location"
              error={error('end_location')}
            />
            {options.factories.length > 0 ? (
              <Field label="Factories (optional)" error={error('factory_ids')}>
                <SelectField
                  multiple
                  title="Factories"
                  placeholder="No factories"
                  options={options.factories.map((factory) => ({
                    value: factory.id,
                    label: factory.name,
                    detail: [factory.account_id, factory.city].filter(Boolean).join(' · ') || null,
                  }))}
                  value={factoryIds}
                  onChange={setFactoryIds}
                  error={error('factory_ids')}
                />
              </Field>
            ) : null}
          </Card>

          <Card>
            <ThemedText type="smallBold" themeColor="textSecondary">
              PASSENGERS ({passengers.length})
            </ThemedText>
            <PassengerPicker
              value={passengers}
              onChange={setPassengers}
              groups={options.user_groups}
              me={me}
              error={passengerError}
            />
          </Card>

          <Card>
            <TextField
              label="Remarks (optional)"
              value={remarks}
              onChangeText={setRemarks}
              placeholder="The purpose of the trip"
              multiline
              style={styles.multiline}
              error={error('remarks')}
            />
            <TextField
              label="Notes (optional)"
              value={notes}
              onChangeText={setNotes}
              placeholder="Anything the approver or driver should know"
              multiline
              style={styles.multiline}
              error={error('notes')}
            />
          </Card>

          {hasFieldErrors ? (
            <ThemedText style={{ color: theme.danger }}>Some details need fixing. They are marked in red above.</ThemedText>
          ) : (
            <FormError error={mutation.error} fields={FIELDS} />
          )}
          <Button title="Send request" loading={mutation.isPending} onPress={submit} />
          <ThemedText type="small" themeColor="textSecondary" style={styles.footnote}>
            The trip waits for approval. A vehicle is assigned after it is approved.
          </ThemedText>
        </ScrollView>
      </KeyboardAvoidingView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  content: { padding: Spacing.three, gap: Spacing.three, paddingBottom: Spacing.six },
  row: { flexDirection: 'row', gap: Spacing.two },
  half: { flex: 1 },
  multiline: { minHeight: 80, paddingTop: Spacing.two, textAlignVertical: 'top' },
  footnote: { textAlign: 'center' },
});

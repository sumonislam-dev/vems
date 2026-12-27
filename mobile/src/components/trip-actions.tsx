import { useMutation, useQueryClient } from '@tanstack/react-query';
import { useState } from 'react';
import { StyleSheet, View } from 'react-native';

import {
  completeTrip,
  startTrip,
  tripQueryKey,
  type CompleteTripInput,
  type StartTripInput,
} from '@/api/endpoints/trips';
import type { TripDetail } from '@/api/types';
import { blankToUndefined, fieldError, FormError, FormSheet } from '@/components/form-sheet';
import { ThemedText } from '@/components/themed-text';
import { Button, TextField } from '@/components/ui';
import { Spacing } from '@/constants/theme';

type Sheet = 'start' | 'complete' | null;

/**
 * Start / Complete for the driver (or staff with edit-trips). Shown from
 * the server's `actions` flags; the server checks again when pressed and
 * its message is shown if it refuses.
 */
export function TripActions({ trip }: { trip: TripDetail }) {
  const [sheet, setSheet] = useState<Sheet>(null);
  const close = () => setSheet(null);

  return (
    <>
      {trip.actions.can_start || trip.actions.can_complete ? (
        <View style={styles.buttons}>
          {trip.actions.can_start ? <Button title="Start trip" onPress={() => setSheet('start')} /> : null}
          {trip.actions.can_complete ? <Button title="Complete trip" onPress={() => setSheet('complete')} /> : null}
        </View>
      ) : null}

      {/* Kept outside the flags: a refresh after an error mustn't pull the form away */}
      {sheet === 'start' ? <StartTripSheet trip={trip} onClose={close} /> : null}
      {sheet === 'complete' ? <CompleteTripSheet trip={trip} onClose={close} /> : null}
    </>
  );
}

/**
 * Saves, then puts the returned trip straight into the cache (the screen
 * updates without a reload) and refreshes the lists. On any error the trip
 * is reloaded too, in case it was already started or completed elsewhere.
 */
function useTripAction<Input>(trip: TripDetail, action: (id: number, input: Input) => Promise<TripDetail>, onDone: () => void) {
  const queryClient = useQueryClient();

  return useMutation({
    mutationFn: (input: Input) => action(trip.id, input),
    onSuccess: (updated) => {
      queryClient.setQueryData(tripQueryKey(trip.id), updated);
      void queryClient.invalidateQueries({ queryKey: ['trips'] });
      onDone();
    },
    onError: () => {
      void queryClient.invalidateQueries({ queryKey: tripQueryKey(trip.id) });
    },
  });
}

function StartTripSheet({ trip, onClose }: { trip: TripDetail; onClose: () => void }) {
  const [odometer, setOdometer] = useState('');
  const mutation = useTripAction<StartTripInput>(trip, startTrip, onClose);

  return (
    <FormSheet
      title="Start trip"
      description={`${trip.trip_number}${trip.vehicle ? ` · ${trip.vehicle.registration_number}` : ''}. You can enter the odometer reading now, or leave it blank.`}
      onClose={onClose}
      busy={mutation.isPending}>
      <TextField
        label="Odometer reading, km (optional)"
        value={odometer}
        onChangeText={setOdometer}
        keyboardType="decimal-pad"
        placeholder="Leave blank if not available"
        error={fieldError(mutation.error, 'odometer_start')}
      />
      <FormError error={mutation.error} fields={['odometer_start']} />
      <Button
        title="Start trip"
        loading={mutation.isPending}
        onPress={() => mutation.mutate({ odometer_start: blankToUndefined(odometer) })}
      />
      <Button title="Cancel" variant="secondary" disabled={mutation.isPending} onPress={onClose} />
    </FormSheet>
  );
}

const COMPLETE_FIELDS = ['odometer_end', 'fuel_consumed', 'fuel_cost', 'other_costs', 'notes'] as const;

function CompleteTripSheet({ trip, onClose }: { trip: TripDetail; onClose: () => void }) {
  const [form, setForm] = useState<Record<(typeof COMPLETE_FIELDS)[number], string>>({
    odometer_end: '',
    fuel_consumed: '',
    fuel_cost: '',
    other_costs: '',
    notes: '',
  });
  const mutation = useTripAction<CompleteTripInput>(trip, completeTrip, onClose);
  const onBoard = trip.passengers.filter((passenger) => passenger.status === 'boarded').length;
  const set = (field: keyof typeof form) => (value: string) => setForm((current) => ({ ...current, [field]: value }));

  const submit = () => {
    const input: CompleteTripInput = {};
    for (const field of COMPLETE_FIELDS) {
      input[field] = blankToUndefined(form[field]);
    }
    mutation.mutate(input);
  };

  return (
    <FormSheet
      title="Complete trip"
      description={`${trip.trip_number}. Record the odometer reading and any costs. All fields are optional.`}
      onClose={onClose}
      busy={mutation.isPending}>
      {onBoard > 0 ? (
        <ThemedText type="small">
          {onBoard === 1 ? '1 passenger is' : `${onBoard} passengers are`} still on board and will be marked as dropped off.
        </ThemedText>
      ) : null}
      <TextField
        label="Odometer reading, km"
        value={form.odometer_end}
        onChangeText={set('odometer_end')}
        keyboardType="decimal-pad"
        placeholder={trip.odometer_start ? `Started at ${Number(trip.odometer_start).toLocaleString('en-US')} km` : 'Leave blank if not available'}
        error={fieldError(mutation.error, 'odometer_end')}
      />
      <TextField
        label="Fuel used, litres"
        value={form.fuel_consumed}
        onChangeText={set('fuel_consumed')}
        keyboardType="decimal-pad"
        error={fieldError(mutation.error, 'fuel_consumed')}
      />
      <TextField
        label="Fuel cost"
        value={form.fuel_cost}
        onChangeText={set('fuel_cost')}
        keyboardType="decimal-pad"
        error={fieldError(mutation.error, 'fuel_cost')}
      />
      <TextField
        label="Other costs"
        value={form.other_costs}
        onChangeText={set('other_costs')}
        keyboardType="decimal-pad"
        error={fieldError(mutation.error, 'other_costs')}
      />
      <TextField
        label="Notes"
        value={form.notes}
        onChangeText={set('notes')}
        multiline
        style={styles.notes}
        error={fieldError(mutation.error, 'notes')}
      />
      <FormError error={mutation.error} fields={[...COMPLETE_FIELDS]} />
      <Button title="Complete trip" loading={mutation.isPending} onPress={submit} />
      <Button title="Cancel" variant="secondary" disabled={mutation.isPending} onPress={onClose} />
    </FormSheet>
  );
}

const styles = StyleSheet.create({
  buttons: { gap: Spacing.two },
  notes: { minHeight: 96, paddingTop: Spacing.two, textAlignVertical: 'top' },
});

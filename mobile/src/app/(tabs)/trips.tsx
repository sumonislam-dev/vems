import { router } from 'expo-router';
import { useState } from 'react';
import { Pressable, StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import type { TripScope } from '@/api/endpoints/trips';
import { useCan } from '@/auth/can';
import { ThemedText } from '@/components/themed-text';
import { ThemedView } from '@/components/themed-view';
import { TripList } from '@/components/trip-list';
import { Button } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';

const SCOPES: { value: TripScope; label: string }[] = [
  { value: 'upcoming', label: 'Upcoming' },
  { value: 'history', label: 'History' },
];

/** Trips not started yet, and finished ones (today's are on Home); requesting a new one */
export default function TripsScreen() {
  const theme = useTheme();
  const [scope, setScope] = useState<TripScope>('upcoming');
  const can = useCan();

  return (
    <ThemedView style={styles.container}>
      <SafeAreaView style={styles.container} edges={['top']}>
        <View style={[styles.segments, { backgroundColor: theme.backgroundElement }]}>
          {SCOPES.map((option) => {
            const selected = option.value === scope;
            return (
              <Pressable
                key={option.value}
                accessibilityRole="tab"
                accessibilityState={{ selected }}
                onPress={() => setScope(option.value)}
                style={[styles.segment, selected && { backgroundColor: theme.background }]}>
                <ThemedText type="smallBold" themeColor={selected ? 'text' : 'textSecondary'}>
                  {option.label}
                </ThemedText>
              </Pressable>
            );
          })}
        </View>
        {can('create-trips') ? (
          <View style={styles.request}>
            <Button title="Request a trip" onPress={() => router.push('/trips/new')} />
          </View>
        ) : null}
        <TripList key={scope} scope={scope} />
      </SafeAreaView>
    </ThemedView>
  );
}

const styles = StyleSheet.create({
  container: { flex: 1 },
  segments: {
    flexDirection: 'row',
    margin: Spacing.three,
    marginBottom: 0,
    padding: Spacing.one,
    borderRadius: Spacing.three,
  },
  request: { marginHorizontal: Spacing.three, marginTop: Spacing.three },
  segment: {
    flex: 1,
    alignItems: 'center',
    paddingVertical: Spacing.two,
    borderRadius: Spacing.two,
  },
});

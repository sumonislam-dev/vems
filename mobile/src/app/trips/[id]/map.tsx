import { Stack, useLocalSearchParams } from 'expo-router';
import { StyleSheet, View } from 'react-native';
import { SafeAreaView } from 'react-native-safe-area-context';

import { ApiError } from '@/api/client';
import { useVehicleLocation } from '@/api/endpoints/vehicle-location';
import { ThemedView } from '@/components/themed-view';
import { Card, Loading, Message } from '@/components/ui';
import { LocationStatus, VehicleMap } from '@/components/vehicle-map';
import { Spacing } from '@/constants/theme';

/**
 * The trip's vehicle on a full-screen map, reloaded every 15 seconds. The
 * server decides who may see it (the people on the trip, once it has
 * started) and says why when it can't be shown.
 */
export default function VehicleMapScreen() {
  const { id } = useLocalSearchParams<{ id: string }>();
  const query = useVehicleLocation(id);
  const location = query.data;

  if (!location?.available) {
    const notFound = query.error instanceof ApiError && query.error.status === 404;

    return (
      <ThemedView style={styles.fill}>
        <Stack.Screen options={{ title: 'Vehicle' }} />
        {location ? (
          <Message text={location.message} />
        ) : query.isError ? (
          <Message
            tone="error"
            text={notFound ? "This trip doesn't exist or you can't see it." : query.error.message}
            onRetry={notFound ? undefined : () => void query.refetch()}
          />
        ) : (
          <Loading />
        )}
      </ThemedView>
    );
  }

  return (
    <View style={styles.fill}>
      <Stack.Screen options={{ title: location.vehicle.registration_number }} />
      <VehicleMap location={location} interactive style={styles.fill} />
      <SafeAreaView edges={['bottom']} style={styles.bottom} pointerEvents="box-none">
        <Card>
          <LocationStatus location={location} />
        </Card>
      </SafeAreaView>
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  bottom: { position: 'absolute', left: Spacing.three, right: Spacing.three, bottom: Spacing.three },
});

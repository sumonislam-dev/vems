import { router } from 'expo-router';
import { useEffect, useRef, useState } from 'react';
import { Pressable, StyleSheet, View, type StyleProp, type ViewStyle } from 'react-native';
import MapView, { Marker, Polyline } from 'react-native-maps';

import { useVehicleLocation } from '@/api/endpoints/vehicle-location';
import type { VehicleLocation } from '@/api/types';
import { ThemedText } from '@/components/themed-text';
import { Button, Card, Loading } from '@/components/ui';
import { Spacing } from '@/constants/theme';
import { useTheme } from '@/hooks/use-theme';
import { formatTimestamp } from '@/lib/format';

export type AvailableLocation = Extract<VehicleLocation, { available: true }>;

/** Around 2 km across: streets readable, the next stops in view */
const DELTA = 0.02;

type MapProps = {
  location: AvailableLocation;
  /** A full map can be moved and zoomed; the small one on the trip only follows the vehicle */
  interactive?: boolean;
  style?: StyleProp<ViewStyle>;
};

/**
 * The vehicle (blue pin) and the route's stops (orange pins, joined in
 * order). The map follows the vehicle as new positions arrive, until the
 * user moves it; "Follow the vehicle" turns that back on.
 */
export function VehicleMap({ location, interactive = false, style }: MapProps) {
  const theme = useTheme();
  const map = useRef<MapView>(null);
  const [following, setFollowing] = useState(true);
  const { latitude, longitude } = location.position;

  useEffect(() => {
    if (following) map.current?.animateCamera({ center: { latitude, longitude } }, { duration: 600 });
  }, [latitude, longitude, following]);

  return (
    <View style={style}>
      <MapView
        ref={map}
        style={StyleSheet.absoluteFill}
        initialRegion={{ latitude, longitude, latitudeDelta: DELTA, longitudeDelta: DELTA }}
        scrollEnabled={interactive}
        zoomEnabled={interactive}
        rotateEnabled={false}
        pitchEnabled={false}
        toolbarEnabled={false}
        onPanDrag={interactive ? () => setFollowing(false) : undefined}>
        {location.stops.length > 1 ? (
          <Polyline coordinates={location.stops} strokeColor={theme.primary} strokeWidth={3} />
        ) : null}
        {location.stops.map((stop, index) => (
          <Marker
            key={`${index}-${stop.name}`}
            coordinate={{ latitude: stop.latitude, longitude: stop.longitude }}
            title={stop.name}
            pinColor="orange"
          />
        ))}
        <Marker
          coordinate={{ latitude, longitude }}
          title={location.vehicle.registration_number}
          description={lastUpdate(location)}
          pinColor={theme.primary}
          zIndex={1}
        />
      </MapView>
      {interactive && !following ? (
        <View style={styles.follow}>
          <Button title="Follow the vehicle" variant="secondary" onPress={() => setFollowing(true)} />
        </View>
      ) : null}
    </View>
  );
}

/** "Updated 10:42 (2 min ago) · 30 km/h", from the server's clock, not the phone's */
export function lastUpdate(location: AvailableLocation): string {
  const { position } = location;
  const minutes = Math.max(
    0,
    Math.round((Date.parse(location.generated_at) - Date.parse(position.last_location_at)) / 60_000),
  );
  const hours = Math.floor(minutes / 60);
  const days = Math.floor(hours / 24);
  const ago =
    minutes < 1
      ? 'just now'
      : minutes < 60
        ? `${minutes} min ago`
        : hours < 48
          ? `${hours} h ago`
          : `${days} days ago`;
  const at = formatTimestamp(position.last_location_at, location.generated_at.slice(0, 10));
  const speed = position.speed_kmh !== null ? ` · ${Math.round(position.speed_kmh)} km/h` : '';

  return `Updated ${at} (${ago})${speed}`;
}

/** The update line, and a warning when the tracker has gone quiet */
export function LocationStatus({ location }: { location: AvailableLocation }) {
  const theme = useTheme();

  return (
    <View style={styles.status}>
      <ThemedText type="smallBold">
        {location.vehicle.registration_number}
        {location.vehicle.name ? ` · ${location.vehicle.name}` : ''}
      </ThemedText>
      <ThemedText type="small" themeColor="textSecondary">
        {lastUpdate(location)}
      </ThemedText>
      {location.position.is_stale ? (
        <ThemedText type="small" style={{ color: theme.danger }}>
          No recent update: the vehicle&apos;s tracker may be off or out of signal. This may not be where it is now.
        </ThemedText>
      ) : null}
    </View>
  );
}

/**
 * On the trip screen (shown when `actions.can_track_vehicle`): a small
 * map of where the vehicle is, and a button to the full map.
 */
export function VehicleLocationCard({ tripId }: { tripId: number }) {
  const theme = useTheme();
  const query = useVehicleLocation(tripId);
  const location = query.data;
  const openMap = () => router.push({ pathname: '/trips/[id]/map', params: { id: String(tripId) } });

  return (
    <Card>
      <ThemedText type="smallBold">Where is the vehicle?</ThemedText>
      {!location ? (
        query.isError ? (
          <ThemedText type="small" style={{ color: theme.danger }}>
            {query.error.message}
          </ThemedText>
        ) : (
          <Loading />
        )
      ) : location.available ? (
        <>
          <Pressable accessibilityRole="button" accessibilityLabel="Open the full map" onPress={openMap}>
            {/* The small map ignores touches, so a tap opens the full map */}
            <View pointerEvents="none">
              <VehicleMap location={location} style={styles.preview} />
            </View>
          </Pressable>
          <LocationStatus location={location} />
          <Button title="Open full map" variant="secondary" onPress={openMap} />
        </>
      ) : (
        <ThemedText type="small" themeColor="textSecondary">
          {location.message}
        </ThemedText>
      )}
    </Card>
  );
}

const styles = StyleSheet.create({
  preview: { height: 180, borderRadius: Spacing.two, overflow: 'hidden' },
  status: { gap: 2 },
  follow: { position: 'absolute', top: Spacing.three, alignSelf: 'center' },
});

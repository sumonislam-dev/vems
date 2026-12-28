import * as Location from 'expo-location';

export type Position = { latitude: number; longitude: number; accuracy: number | null };

/** A reason the position couldn't be read, worded for the user */
export class LocationError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'LocationError';
  }
}

/** A fix this recent and this precise is good enough for a check-in */
const MAX_AGE_MS = 60_000;
const REQUIRED_ACCURACY_M = 100;
const TIMEOUT_MS = 15_000;

/**
 * Where the phone is now, for passenger check-in and check-out and the
 * attendance actions (the server requires it). Asks for permission the first time. Uses a recent fix when
 * there is one, so the button responds quickly; otherwise waits for a new
 * one, up to 15 seconds.
 */
export async function currentPosition(): Promise<Position> {
  const permission = await Location.requestForegroundPermissionsAsync();
  if (permission.status !== 'granted') {
    throw new LocationError(
      permission.canAskAgain
        ? 'VEMS needs your location to record this.'
        : 'Location is turned off for VEMS. Allow it in your phone settings to continue.',
    );
  }

  const recent = await Location.getLastKnownPositionAsync({
    maxAge: MAX_AGE_MS,
    requiredAccuracy: REQUIRED_ACCURACY_M,
  });
  const fix = recent ?? (await withTimeout(Location.getCurrentPositionAsync({ accuracy: Location.Accuracy.Balanced })));

  return { latitude: fix.coords.latitude, longitude: fix.coords.longitude, accuracy: fix.coords.accuracy ?? null };
}

async function withTimeout<T>(promise: Promise<T>): Promise<T> {
  let timer: ReturnType<typeof setTimeout> | undefined;
  const timeout = new Promise<never>((_, reject) => {
    timer = setTimeout(
      () => reject(new LocationError("Couldn't find your location. Check that location is on and try again.")),
      TIMEOUT_MS,
    );
  });

  try {
    return await Promise.race([promise, timeout]);
  } catch (error) {
    if (__DEV__) console.warn('Location failed:', error);
    if (error instanceof LocationError) throw error;
    throw new LocationError("Couldn't find your location. Check that location is on and try again.");
  } finally {
    clearTimeout(timer);
  }
}

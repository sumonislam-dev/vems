export interface GpsPosition {
    latitude: number;
    longitude: number;
    gps_accuracy_meters: number;
}

export const LOCATION_REQUIRED_MESSAGE = 'Turn on location for this site, then try again. Check-in and check-out need your location.';

/**
 * The browser's current position. Rejects when location is off, denied,
 * unavailable, or not answered in time. Check-in and check-out use this.
 */
export function getRequiredPosition(): Promise<GpsPosition> {
    return new Promise((resolve, reject) => {
        if (!navigator.geolocation) {
            reject(new Error(LOCATION_REQUIRED_MESSAGE));
            return;
        }

        navigator.geolocation.getCurrentPosition(
            (position) =>
                resolve({
                    latitude: position.coords.latitude,
                    longitude: position.coords.longitude,
                    gps_accuracy_meters: position.coords.accuracy,
                }),
            () => reject(new Error(LOCATION_REQUIRED_MESSAGE)),
            { enableHighAccuracy: true, timeout: 15000, maximumAge: 0 },
        );
    });
}

/** Breaks don't need location: returns {} when it is unavailable. */
export function getOptionalPosition(): Promise<Partial<GpsPosition>> {
    return getRequiredPosition().catch(() => ({}));
}

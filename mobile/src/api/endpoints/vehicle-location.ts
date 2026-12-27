import { useQuery } from '@tanstack/react-query';

import { api } from '@/api/client';
import type { VehicleLocation } from '@/api/types';

/** How often the position is reloaded while a map is on screen */
const REFRESH_MS = 15_000;

export function getVehicleLocation(tripId: number | string): Promise<VehicleLocation> {
  return api<VehicleLocation>(`/trips/${tripId}/vehicle-location`);
}

/**
 * Where the trip's vehicle is, reloaded every 15 seconds while a screen
 * using it is open and the app is in front. The small map on the trip and
 * the full map share one request.
 */
export function useVehicleLocation(tripId: number | string) {
  return useQuery({
    queryKey: ['vehicle-location', String(tripId)],
    queryFn: () => getVehicleLocation(tripId),
    refetchInterval: REFRESH_MS,
    staleTime: REFRESH_MS,
  });
}

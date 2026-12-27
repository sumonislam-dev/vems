import { api } from '@/api/client';
import type { Paginated, Trip, TripDetail } from '@/api/types';

export type TripScope = 'today' | 'upcoming' | 'history';

export function listTrips(scope: TripScope, page = 1): Promise<Paginated<Trip>> {
  return api('/trips', { query: { scope, page, per_page: 20 } });
}

/** One trip with its passengers and the actions this user may take */
export async function getTrip(id: number | string): Promise<TripDetail> {
  const response = await api<{ data: TripDetail }>(`/trips/${id}`);

  return response.data;
}

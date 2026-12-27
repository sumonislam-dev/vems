import { api } from '@/api/client';
import type { Paginated, Trip, TripDetail } from '@/api/types';

export type TripScope = 'today' | 'upcoming' | 'history';

/** The cache key of one trip, the same wherever the trip is read or updated */
export const tripQueryKey = (id: number | string) => ['trip', String(id)] as const;

export function listTrips(scope: TripScope, page = 1): Promise<Paginated<Trip>> {
  return api('/trips', { query: { scope, page, per_page: 20 } });
}

/** One trip with its passengers and the actions this user may take */
export async function getTrip(id: number | string): Promise<TripDetail> {
  const response = await api<{ data: TripDetail }>(`/trips/${id}`);

  return response.data;
}

/** Numbers are sent as typed ("75500.5"); left out when blank. */
export type StartTripInput = { odometer_start?: string };

export type CompleteTripInput = {
  odometer_end?: string;
  fuel_consumed?: string;
  fuel_cost?: string;
  other_costs?: string;
  notes?: string;
};

/** Start the trip (the assigned driver, or staff with edit-trips); returns the updated trip */
export async function startTrip(id: number, input: StartTripInput): Promise<TripDetail> {
  const response = await api<{ data: TripDetail }>(`/trips/${id}/start`, { method: 'POST', body: input });

  return response.data;
}

/** Complete the trip; passengers still on board are dropped off. Returns the updated trip. */
export async function completeTrip(id: number, input: CompleteTripInput): Promise<TripDetail> {
  const response = await api<{ data: TripDetail }>(`/trips/${id}/complete`, { method: 'POST', body: input });

  return response.data;
}

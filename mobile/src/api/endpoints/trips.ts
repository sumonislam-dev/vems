import { api } from '@/api/client';
import type { Paginated, Trip } from '@/api/types';

export type TripScope = 'today' | 'upcoming' | 'history';

export function listTrips(scope: TripScope, page = 1): Promise<Paginated<Trip>> {
  return api('/trips', { query: { scope, page, per_page: 20 } });
}

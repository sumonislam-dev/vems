import { api } from '@/api/client';
import type { TripDetail } from '@/api/types';

/** A person who can be added as a passenger (TripOptionsController::person) */
export type Person = {
  id: number;
  name: string;
  employee_id: string | null;
  department: string | null;
};

type Option = { value: string; label: string };

/** GET /trips/options: the choices for the request form, limited to the user's zone */
export type TripOptions = {
  trip_types: (Option & { counts_attendance: boolean })[];
  priorities: Option[];
  default_department_id: number | null;
  departments: { id: number; name: string }[];
  routes: { id: number; name: string; stops: { id: number; name: string; order: number }[] }[];
  factories: { id: number; name: string; account_id: string | null; city: string | null }[];
  logistics: { id: number; name: string }[];
  user_groups: { id: number; name: string; users: Person[] }[];
  can_assign_vehicle: boolean;
  vehicles: unknown[];
};

/**
 * What the app sends to POST /trips: one trip on one date (no recurring
 * requests in the app). Blank optional fields are left out. No vehicle:
 * Logistics assigns one after approval.
 */
export type TripRequestInput = {
  trip_type: string;
  priority: string;
  /** "2026-12-28" */
  scheduled_date: string;
  /** "09:00" */
  scheduled_start_time: string;
  scheduled_end_time: string;
  department_id?: number;
  vehicle_route_id?: number;
  start_location?: string;
  end_location?: string;
  factory_ids?: number[];
  passengers?: { user_id: number }[];
  remarks?: string;
  notes?: string;
};

export const tripOptionsKey = ['trip-options'] as const;

export async function getTripOptions(): Promise<TripOptions> {
  const response = await api<{ data: TripOptions }>('/trips/options');

  return response.data;
}

/** Active employees by name or employee ID; the first 20 without a search */
export async function searchPassengers(search: string): Promise<Person[]> {
  const response = await api<{ data: Person[] }>('/trips/options/passengers', { query: { search, limit: 30 } });

  return response.data;
}

/** Saves the request as pending; the approvers are notified */
export async function requestTrip(input: TripRequestInput): Promise<TripDetail> {
  const response = await api<{ data: TripDetail }>('/trips', { method: 'POST', body: input });

  return response.data;
}

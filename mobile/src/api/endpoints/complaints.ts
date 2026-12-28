import { api } from '@/api/client';
import type { Complaint, Paginated } from '@/api/types';

type Choice = { value: string; label: string };

/** A trip the user may file about: one they requested, rode on or drove, in the last 60 days */
export type ComplaintTrip = {
  id: number;
  trip_number: string;
  scheduled_date: string | null;
  scheduled_start_time: string | null;
  trip_type: string | null;
  status: string;
  start_location: string | null;
  end_location: string | null;
};

/** GET /complaints/options */
export type ComplaintOptions = {
  types: Choice[];
  categories: Choice[];
  trips: ComplaintTrip[];
};

/** What the app sends. Priority is left to staff, who set it during triage. */
export type ComplaintInput = {
  trip_id: number;
  type: string;
  category: string;
  subject: string;
  description: string;
  driver_rating?: number;
  vehicle_rating?: number;
  is_anonymous: boolean;
};

export const complaintsKey = ['complaints'] as const;
export const complaintKey = (id: number | string) => ['complaint', String(id)] as const;

export async function getComplaintOptions(): Promise<ComplaintOptions> {
  const response = await api<{ data: ComplaintOptions }>('/complaints/options');

  return response.data;
}

/** The user's own complaints, or everyone's for staff with view-complaints; newest first */
export function listComplaints(page = 1): Promise<Paginated<Complaint>> {
  return api('/complaints', { query: { page, per_page: 20 } });
}

export async function getComplaint(id: number | string): Promise<Complaint> {
  const response = await api<{ data: Complaint }>(`/complaints/${id}`);

  return response.data;
}

export async function fileComplaint(input: ComplaintInput): Promise<Complaint> {
  const response = await api<{ data: Complaint }>('/complaints', { method: 'POST', body: input });

  return response.data;
}

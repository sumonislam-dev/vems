import { api } from '@/api/client';
import type { TripPassenger } from '@/api/types';

export type PassengerAction = 'check_in' | 'check_out' | 'no_show';

const PATHS: Record<PassengerAction, string> = {
  check_in: 'check-in',
  check_out: 'check-out',
  no_show: 'no-show',
};

/** What is sent. The key makes a resend safe: the server returns the first result. */
export type PassengerActionBody = {
  idempotency_key: string;
  /** When the button was tapped, "2026-12-27T10:30:05+06:00" (see dhakaTimestamp) */
  event_time: string;
  /** Required for check-in and check-out, not sent for no-show */
  latitude?: number;
  longitude?: number;
  gps_accuracy_meters?: number;
};

export type PassengerActionResult = {
  data: TripPassenger;
  event: { id: number; event_type: PassengerAction; event_time: string | null; idempotency_key: string | null };
};

/** Check a passenger in or out, or mark them as a no-show */
export function recordPassenger(
  tripId: number,
  passengerId: number,
  action: PassengerAction,
  body: PassengerActionBody,
): Promise<PassengerActionResult> {
  return api(`/trips/${tripId}/passengers/${passengerId}/${PATHS[action]}`, { method: 'POST', body });
}

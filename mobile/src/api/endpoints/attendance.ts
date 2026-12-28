import { api } from '@/api/client';
import type { AttendanceActions, AttendanceDay, AttendanceEvent, AttendanceToday } from '@/api/types';

export const attendanceTodayKey = ['attendance', 'today'] as const;

export type AttendanceAction = 'break_start' | 'break_end' | 'check_out';

const PATHS: Record<AttendanceAction, string> = {
  break_start: 'break-start',
  break_end: 'break-end',
  check_out: 'check-out',
};

/** Location is required for every action; the key makes a resend safe */
export type AttendanceActionBody = {
  idempotency_key: string;
  latitude: number;
  longitude: number;
  gps_accuracy_meters?: number;
};

export type AttendanceActionResult = {
  data: AttendanceDay;
  event: AttendanceEvent;
  actions: AttendanceActions;
};

/** Today's attendance day, the buttons allowed now, and today's trips */
export async function getAttendanceToday(): Promise<AttendanceToday> {
  const response = await api<{ data: AttendanceToday }>('/attendance/today');

  return response.data;
}

/** Start or end a break, or end the day (which also checks out of running trips) */
export function recordAttendance(action: AttendanceAction, body: AttendanceActionBody): Promise<AttendanceActionResult> {
  return api(`/attendance/${PATHS[action]}`, { method: 'POST', body });
}

/**
 * Hand-written shapes of the API responses. They mirror the Laravel API
 * Resources in app/Http/Resources/Api/V1; keep the two in step.
 */

export type User = {
  id: number;
  name: string;
  username: string | null;
  email: string | null;
  employee_id: string | null;
  designation: string | null;
  user_type: 'employee' | 'driver' | 'admin' | null;
  official_phone: string | null;
  department: { id: number; name: string } | null;
  driver_status?: string | null;
  attendance_mode: 'biometric' | 'self_service';
};

/** GET /auth/me */
export type Profile = {
  user: User;
  roles: string[];
  permissions: string[];
};

/** POST /auth/login */
export type LoginResponse = Profile & {
  token: string;
  token_type: 'Bearer';
  expires_at: string;
};

export type TripStatus = 'pending' | 'approved' | 'assigned' | 'in_progress' | 'completed' | 'rejected' | 'cancelled';

/** TripResource */
export type Trip = {
  id: number;
  trip_number: string;
  status: TripStatus;
  trip_type: string | null;
  schedule_type: string | null;
  scheduled_date: string | null;
  scheduled_start_time: string | null;
  scheduled_end_time: string | null;
  start_location: string | null;
  end_location: string | null;
  actual_start_time: string | null;
  actual_end_time: string | null;
  vehicle: { id: number; registration_number: string; name: string } | null;
  driver: { id: number; name: string } | null;
  route?: { id: number; name: string } | null;
  requester?: { id: number; name: string } | null;
  department?: { id: number; name: string } | null;
  passenger_count?: number;
};

export type PassengerStatus = 'pending' | 'boarded' | 'completed' | 'no_show';

export type Stop = { id: number; name: string; latitude: number | null; longitude: number | null };

/** TripPassengerResource */
export type TripPassenger = {
  id: number;
  status: PassengerStatus;
  user: { id: number; name: string; employee_id: string | null } | null;
  pickup_stop: Stop | null;
  dropoff_stop: Stop | null;
  boarded_at: string | null;
  dropped_at: string | null;
};

/** What this user may do with the trip right now (TripDetailResource::actionsFor) */
export type TripActions = {
  can_approve: boolean;
  can_reject: boolean;
  can_start: boolean;
  can_complete: boolean;
  can_record_passengers: boolean;
  my_passenger_id: number | null;
  can_check_in_self: boolean;
  /** The vehicle on the map: people on the trip, once it has started */
  can_track_vehicle: boolean;
};

/** TripDetailResource: GET /trips/{id} */
export type TripDetail = Trip & {
  description: string | null;
  /** Decimal strings, e.g. "12345.00" */
  odometer_start: string | null;
  odometer_end: string | null;
  /** Set on a rejected trip: the approver's reason */
  rejection_reason: string | null;
  passengers: TripPassenger[];
  actions: TripActions;
};

/** A Laravel paginated resource collection */
export type Paginated<T> = {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
};

/** attendance_records.status, plus not_checked_in before the day opens */
export type AttendanceStatus = 'not_checked_in' | 'checked_in' | 'on_break' | 'checked_out';

export type AttendanceEvent = {
  id: number;
  event_type: 'check_in' | 'break_start' | 'break_end' | 'check_out';
  /** "2026-12-27T09:12:00+06:00" */
  event_time: string | null;
  location_name: string | null;
  /** false when it was corrected later */
  is_valid: boolean;
  idempotency_key: string | null;
};

/** AttendanceDayResource: one attendance day */
export type AttendanceDay = {
  id: number;
  work_date: string;
  status: Exclude<AttendanceStatus, 'not_checked_in'>;
  check_in_at: string | null;
  check_out_at: string | null;
  break_minutes: number;
  gross_minutes: number | null;
  net_minutes: number | null;
  overtime_minutes: number;
  used_transport: boolean;
  has_anomaly: boolean;
  /** The trip whose check-in opened the day */
  trip?: { id: number; trip_number: string } | null;
  events?: AttendanceEvent[];
};

/** AttendanceService::allowedActions */
export type AttendanceActions = {
  can_start_break: boolean;
  can_end_break: boolean;
  can_check_out: boolean;
};

/** One of today's trips with the one action it allows now (TodayTripRows) */
export type AttendanceTripRow = {
  trip_id: number;
  trip_number: string;
  trip_type: string | null;
  /** "09:00" */
  start_time: string;
  trip_status: string;
  role: 'driver' | 'passenger';
  passenger_id: number | null;
  stage: 'pickup' | 'dropoff' | null;
  stop_name: string | null;
  action: 'start' | 'check_in' | 'check_out' | null;
  done: boolean;
  state: 'current' | 'upcoming' | 'done';
  /** Whether checking in on this trip opens the attendance day */
  counts_attendance: boolean;
};

/** GET /attendance/today */
export type AttendanceToday = {
  date: string;
  attendance_mode: 'biometric' | 'self_service';
  status: AttendanceStatus;
  day: AttendanceDay | null;
  actions: AttendanceActions;
  trips: AttendanceTripRow[];
};

/** GET /trips/{id}/vehicle-location (TripVehicleLocationService::forUser) */
export type VehicleLocation =
  | {
      available: true;
      vehicle: { registration_number: string; name: string };
      position: {
        latitude: number;
        longitude: number;
        speed_kmh: number | null;
        /** "2026-12-27T10:42:10+06:00" */
        last_location_at: string;
        /** No report for a while: the tracker may be off or out of signal */
        is_stale: boolean;
      };
      /** The route's stops, in order */
      stops: { name: string; latitude: number; longitude: number }[];
      generated_at: string;
    }
  | {
      available: false;
      reason: 'not_on_trip' | 'no_vehicle' | 'trip_closed' | 'not_started' | 'no_position';
      message: string;
    };

export type ComplaintStatus = 'open' | 'in_review' | 'resolved' | 'closed';

/** ComplaintResource: a complaint or feedback about a trip */
export type Complaint = {
  id: number;
  type: 'complaint' | 'feedback';
  category: string;
  category_label: string;
  subject: string;
  description: string;
  /** 1 to 5, or null when not given */
  driver_rating: number | null;
  vehicle_rating: number | null;
  /** Set by staff during triage */
  priority: string;
  status: ComplaintStatus;
  is_anonymous: boolean;
  /** Filed by this user */
  is_mine: boolean;
  trip: { id: number; trip_number: string; scheduled_date: string | null } | null;
  /** null on an anonymous entry, for everyone but its author */
  submitter: { id: number; name: string } | null;
  assignee?: { id: number; name: string } | null;
  resolver?: { id: number; name: string } | null;
  resolution_notes: string | null;
  resolved_at: string | null;
  closed_at: string | null;
  created_at: string | null;
};

/**
 * One in-app notification, the same as the web's bell. `type` says what
 * happened (trip_status_updated, trip_vehicle_assigned, complaint_submitted,
 * document_expiry, ...); `payload` holds the ids that open a screen.
 */
export type AppNotification = {
  id: string;
  type: string | null;
  message: string | null;
  payload: {
    trip_id?: number;
    complaint_id?: number;
    [key: string]: unknown;
  };
  read_at: string | null;
  created_at: string | null;
};

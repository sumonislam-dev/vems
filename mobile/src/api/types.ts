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

/** A Laravel paginated resource collection */
export type Paginated<T> = {
  data: T[];
  meta: { current_page: number; last_page: number; per_page: number; total: number };
};

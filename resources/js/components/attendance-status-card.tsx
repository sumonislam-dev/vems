import { TripLastPositionButton } from '@/components/trip-last-position-button';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { getOptionalPosition, getRequiredPosition, type GpsPosition, LOCATION_REQUIRED_MESSAGE } from '@/lib/current-position';
import type { AttendanceStatusSummary, AttendanceTripRow } from '@/types/attendance';
import { Link, router } from '@inertiajs/react';
import { CalendarClock, Car, Clock, Coffee, LogIn, LogOut } from 'lucide-react';
import { useState } from 'react';

interface AttendanceStatusCardProps {
    status: AttendanceStatusSummary;
}

/** trips.trip_type values (as stored, see TripFormRequest::TRIP_TYPES) */
const TRIP_TYPE_LABELS: Record<string, string> = {
    inspection: 'Inspection',
    'pick-up': 'Pick-up',
    'drop-off': 'Drop-off',
    training: 'Training',
    complaints: 'Complaints',
    CVV: 'CVV',
    'Incident Inspection': 'Incident Inspection',
    officials: 'Officials',
    Assigned: 'Assigned',
};

/** Pickups and drop-offs have a stop; they don't count as attendance */
const STOP_TRIP_TYPES = ['pick-up', 'drop-off'];

function tripTypeLabel(row: AttendanceTripRow): string {
    return (row.trip_type && TRIP_TYPE_LABELS[row.trip_type]) || row.trip_type || 'General';
}

function hasStops(row: AttendanceTripRow): boolean {
    return STOP_TRIP_TYPES.includes(row.trip_type ?? '');
}

function tripDetail(row: AttendanceTripRow): string {
    const role = row.role === 'driver' ? 'Driving' : null;
    const stop =
        row.role === 'passenger' && hasStops(row) && row.stop_name ? `${row.stage === 'pickup' ? 'Pickup' : 'Drop-off'} — ${row.stop_name}` : null;

    return [tripTypeLabel(row), role ?? stop].filter(Boolean).join(' · ');
}

/** Every trip row uses Check In / Check Out; a driver's row starts the trip */
function actionLabel(row: AttendanceTripRow): string {
    if (row.action === 'start') return 'Start trip';

    return row.action === 'check_in' ? 'Check In' : 'Check Out';
}

function formatTime(value: string | null): string {
    if (!value) return '';
    return new Date(value).toLocaleTimeString(undefined, { hour: '2-digit', minute: '2-digit' });
}

function formatDuration(minutes: number | null): string {
    if (!minutes && minutes !== 0) return '—';
    const hours = Math.floor(minutes / 60);
    const mins = minutes % 60;
    return `${hours}h ${mins}m`;
}

/**
 * The single attendance banner. Top: the day's status and its controls.
 * Below: today's trips, each with its one action (Check In / Check Out / Start trip).
 */
export function AttendanceStatusCard({ status }: AttendanceStatusCardProps) {
    const [submitting, setSubmitting] = useState(false);
    const [locationError, setLocationError] = useState<string | null>(null);

    /**
     * Check-in and check-out need the browser's location (saved as the Google
     * coordinates for the record). Breaks and starting a trip don't.
     */
    const post = async (url: string, { needsLocation = true }: { needsLocation?: boolean } = {}) => {
        setSubmitting(true);
        setLocationError(null);

        let gps: Partial<GpsPosition> = {};
        if (needsLocation) {
            try {
                gps = await getRequiredPosition();
            } catch (error) {
                setLocationError(error instanceof Error ? error.message : LOCATION_REQUIRED_MESSAGE);
                setSubmitting(false);
                return;
            }
        } else {
            gps = await getOptionalPosition();
        }

        router.post(
            url,
            { ...gps, idempotency_key: crypto.randomUUID() },
            {
                preserveScroll: true,
                onError: (errors) => {
                    if (errors.latitude || errors.longitude) {
                        setLocationError(LOCATION_REQUIRED_MESSAGE);
                    }
                },
                onFinish: () => setSubmitting(false),
            },
        );
    };

    /** The one action a trip row offers right now; the trip's own page handles the rest */
    const runTripAction = (row: AttendanceTripRow) => {
        if (row.action === 'start') {
            post(route('trips.start', row.trip_id), { needsLocation: false });
        } else if (row.action === 'check_in' && row.passenger_id) {
            post(route('trips.passengers.check-in', { trip: row.trip_id, tripPassenger: row.passenger_id }));
        } else if (row.action === 'check_out' && row.passenger_id) {
            post(route('trips.passengers.check-out', { trip: row.trip_id, tripPassenger: row.passenger_id }));
        }
    };

    return (
        <Card>
            <CardContent className="space-y-4 py-4">
                <div className="flex flex-wrap items-center justify-between gap-4">
                    <div className="flex items-center gap-3">
                        <div className="flex h-10 w-10 items-center justify-center rounded-full bg-slate-100 dark:bg-slate-800">
                            {status.status === 'checked_in' ? (
                                <Clock className="h-5 w-5 text-green-700 dark:text-green-300" />
                            ) : (
                                <CalendarClock className="h-5 w-5 text-slate-600 dark:text-slate-300" />
                            )}
                        </div>
                        <div>
                            <p className="font-semibold text-foreground">
                                {status.status === 'not_checked_in' && 'Not on a trip yet'}
                                {(status.status === 'checked_in' || status.status === 'on_break') &&
                                    `On a trip since ${formatTime(status.check_in_at)}`}
                                {status.status === 'checked_out' && `Day closed at ${formatTime(status.check_out_at)}`}
                            </p>
                            <div className="mt-1 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                                {status.status === 'not_checked_in' && (
                                    <span>Attendance counts on training, inspection, complaints and incident inspection trips.</span>
                                )}
                                {status.status === 'checked_out' && (
                                    <span>
                                        Worked {formatDuration(status.net_minutes)}
                                        {status.overtime_minutes > 0 && ` · Overtime ${status.overtime_minutes}m`}
                                    </span>
                                )}
                            </div>
                        </div>
                    </div>

                    <div className="flex flex-wrap gap-2">
                        {status.status === 'checked_in' && (
                            <>
                                <Button variant="outline" size="sm" disabled={submitting} onClick={() => post('/attendance/break-start')}>
                                    <Coffee className="mr-2 h-4 w-4" />
                                    Start Break
                                </Button>
                                <Button size="sm" disabled={submitting} onClick={() => post('/attendance/check-out')}>
                                    <LogOut className="mr-2 h-4 w-4" />
                                    End day
                                </Button>
                            </>
                        )}
                        {status.status === 'on_break' && (
                            <Button size="sm" disabled={submitting} onClick={() => post('/attendance/break-end')}>
                                <Coffee className="mr-2 h-4 w-4" />
                                End Break
                            </Button>
                        )}
                    </div>
                </div>

                {locationError && (
                    <p role="alert" className="text-sm font-medium text-destructive">
                        {locationError}
                    </p>
                )}

                {status.trips.length > 0 && (
                    <div>
                        <p className="mb-2 text-xs font-medium tracking-wide text-muted-foreground uppercase">Today's trips</p>
                        <div className="space-y-2">
                            {status.trips.map((row) => (
                                <div
                                    key={row.trip_id}
                                    className={`flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3 ${
                                        row.state === 'current' ? 'border-primary bg-primary/5' : ''
                                    } ${row.state === 'done' ? 'opacity-60' : ''}`}
                                >
                                    <div className="min-w-0">
                                        <Link
                                            href={route('trips.show', row.trip_id)}
                                            className="text-sm font-medium text-foreground underline-offset-4 hover:underline"
                                        >
                                            {row.start_time} · {row.trip_number}
                                        </Link>
                                        <p className="text-xs text-muted-foreground">{tripDetail(row)}</p>
                                    </div>
                                    <div className="flex items-center gap-2">
                                        <Badge variant={row.state === 'current' ? 'default' : 'outline'} className="text-xs">
                                            {row.state === 'current' ? 'Now' : row.state === 'done' ? 'Done' : 'Upcoming'}
                                        </Badge>
                                        {row.state !== 'done' && <TripLastPositionButton tripId={row.trip_id} />}
                                        {row.action && (
                                            <Button size="sm" disabled={submitting} onClick={() => runTripAction(row)}>
                                                {row.action === 'check_in' && <LogIn className="mr-2 h-4 w-4" />}
                                                {row.action === 'check_out' && <LogOut className="mr-2 h-4 w-4" />}
                                                {row.action === 'start' && <Car className="mr-2 h-4 w-4" />}
                                                {actionLabel(row)}
                                            </Button>
                                        )}
                                    </div>
                                </div>
                            ))}
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

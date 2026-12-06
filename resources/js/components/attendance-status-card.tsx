import { TripLastPositionButton } from '@/components/trip-last-position-button';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent } from '@/components/ui/card';
import { Dialog, DialogContent, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import type { AttendanceStatusSummary, AttendanceTripRow, Factory } from '@/types/attendance';
import { Link, router } from '@inertiajs/react';
import { CalendarClock, Car, Clock, Coffee, LogIn, LogOut } from 'lucide-react';
import { useState } from 'react';

interface AttendanceStatusCardProps {
    status: AttendanceStatusSummary;
    factories: Factory[];
}

/** Trip types that have a pickup and drop-off stop (trips.trip_type, as in Trip::getTripTypeLabel()) */
const STOP_TRIP_TYPES = ['Pick-up', 'Drop-off'];

function tripTypeLabel(row: AttendanceTripRow): string {
    return row.trip_type || 'General';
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

/** Stop trips say Check In / Check Out; the rest (inspection, training, ...) say Board / Get off */
function actionLabel(row: AttendanceTripRow): string {
    if (row.action === 'start') return 'Start trip';
    if (hasStops(row)) return row.action === 'check_in' ? 'Check In' : 'Check Out';

    return row.action === 'check_in' ? 'Board' : 'Get off';
}

function getCurrentPosition(): Promise<{ latitude?: number; longitude?: number; gps_accuracy_meters?: number }> {
    return new Promise((resolve) => {
        if (!navigator.geolocation) {
            resolve({});
            return;
        }

        navigator.geolocation.getCurrentPosition(
            (position) =>
                resolve({
                    latitude: position.coords.latitude,
                    longitude: position.coords.longitude,
                    gps_accuracy_meters: position.coords.accuracy,
                }),
            () => resolve({}),
            { timeout: 5000 },
        );
    });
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

export function AttendanceStatusCard({ status, factories }: AttendanceStatusCardProps) {
    const [checkoutOpen, setCheckoutOpen] = useState(false);
    const [factoryId, setFactoryId] = useState<string>('');
    const [locationName, setLocationName] = useState('');
    const [submitting, setSubmitting] = useState(false);

    const post = async (url: string, extra: Record<string, unknown> = {}) => {
        setSubmitting(true);
        const gps = await getCurrentPosition();
        router.post(
            url,
            {
                ...gps,
                idempotency_key: crypto.randomUUID(),
                ...extra,
            },
            {
                preserveScroll: true,
                onFinish: () => setSubmitting(false),
            },
        );
    };

    const handleCheckOutSubmit = () => {
        setCheckoutOpen(false);
        post('/attendance/check-out', {
            factory_id: factoryId || null,
            location_name: locationName || null,
        });
        setFactoryId('');
        setLocationName('');
    };

    /** The one action a trip row offers right now; the trip's own page handles the rest */
    const runTripAction = (row: AttendanceTripRow) => {
        if (row.action === 'start') {
            post(route('trips.start', row.trip_id));
        } else if (row.action === 'check_in' && row.passenger_id) {
            post(route('trips.passengers.check-in', { trip: row.trip_id, tripPassenger: row.passenger_id }));
        } else if (row.action === 'check_out' && row.passenger_id) {
            post(route('trips.passengers.check-out', { trip: row.trip_id, tripPassenger: row.passenger_id }));
        }
    };

    return (
        <Card>
            <CardContent className="flex flex-wrap items-center justify-between gap-4 py-4">
                <div className="flex items-center gap-3">
                    <div className="flex h-10 w-10 items-center justify-center rounded-full bg-slate-100 dark:bg-slate-800">
                        {status.status === 'on_break' ? (
                            <Coffee className="h-5 w-5 text-amber-600 dark:text-amber-400" />
                        ) : status.status === 'checked_in' ? (
                            <Clock className="h-5 w-5 text-green-700 dark:text-green-300" />
                        ) : (
                            <CalendarClock className="h-5 w-5 text-slate-600 dark:text-slate-300" />
                        )}
                    </div>
                    <div>
                        <p className="font-semibold text-foreground">
                            {status.status === 'not_checked_in' && 'Not checked in'}
                            {status.status === 'checked_in' && `Checked in since ${formatTime(status.check_in_at)}`}
                            {status.status === 'on_break' && `On break since ${formatTime(status.check_in_at)}`}
                            {status.status === 'checked_out' && `Checked out at ${formatTime(status.check_out_at)}`}
                        </p>
                        <div className="mt-1 flex flex-wrap items-center gap-2 text-sm text-muted-foreground">
                            {status.status === 'checked_out' && (
                                <span>
                                    Worked {formatDuration(status.net_minutes)}
                                    {status.overtime_minutes > 0 && ` · Overtime ${status.overtime_minutes}m`}
                                </span>
                            )}
                            {(status.status === 'checked_in' || status.status === 'on_break') && status.break_minutes > 0 && (
                                <span>{status.break_minutes}m break so far</span>
                            )}
                        </div>
                    </div>
                </div>

                <div className="flex gap-2">
                    {status.status === 'not_checked_in' && (
                        <Button disabled={submitting} onClick={() => post('/attendance/check-in')}>
                            <LogIn className="mr-2 h-4 w-4" />
                            Check In
                        </Button>
                    )}
                    {status.status === 'checked_in' && (
                        <>
                            <Button variant="outline" disabled={submitting} onClick={() => post('/attendance/break-start')}>
                                <Coffee className="mr-2 h-4 w-4" />
                                Start Break
                            </Button>
                            <Button disabled={submitting} onClick={() => setCheckoutOpen(true)}>
                                <LogOut className="mr-2 h-4 w-4" />
                                Check Out
                            </Button>
                        </>
                    )}
                    {status.status === 'on_break' && (
                        <Button disabled={submitting} onClick={() => post('/attendance/break-end')}>
                            <Coffee className="mr-2 h-4 w-4" />
                            End Break
                        </Button>
                    )}
                </div>
            </CardContent>

            {status.trips.length > 0 && (
                <CardContent className="border-t pt-4">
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
                </CardContent>
            )}

            <Dialog open={checkoutOpen} onOpenChange={setCheckoutOpen}>
                <DialogContent>
                    <DialogHeader>
                        <DialogTitle>Check Out</DialogTitle>
                    </DialogHeader>
                    <div className="space-y-4">
                        <div className="space-y-2">
                            <Label htmlFor="attendance_factory_id">Factory visited (optional)</Label>
                            <Select name="factory_id" value={factoryId} onValueChange={setFactoryId}>
                                <SelectTrigger id="attendance_factory_id">
                                    <SelectValue placeholder="Select a factory" />
                                </SelectTrigger>
                                <SelectContent>
                                    {factories.map((factory) => (
                                        <SelectItem key={factory.id} value={String(factory.id)}>
                                            {factory.name}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        <div className="space-y-2">
                            <Label htmlFor="attendance_location_name">Location name (optional)</Label>
                            <Input
                                id="attendance_location_name"
                                name="location_name"
                                value={locationName}
                                onChange={(e) => setLocationName(e.target.value)}
                                placeholder="e.g. Factory main gate"
                            />
                        </div>
                    </div>
                    <DialogFooter>
                        <Button variant="outline" onClick={() => setCheckoutOpen(false)}>
                            Cancel
                        </Button>
                        <Button onClick={handleCheckOutSubmit}>Confirm Check Out</Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>
        </Card>
    );
}

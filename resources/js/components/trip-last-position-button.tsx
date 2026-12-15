import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { hasPermission } from '@/lib/permissions';
import { vehicleIcon } from '@/lib/vehicle-marker';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import 'leaflet/dist/leaflet.css';
import { Radar } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { MapContainer, Marker, Popup, TileLayer, useMap } from 'react-leaflet';

/** Refresh interval while the dialog is open, in milliseconds */
const REFRESH_MS = 15000;

const DEFAULT_CENTER: [number, number] = [23.8103, 90.4125];

interface LastPosition {
    available: true;
    vehicle: { registration_number: string; name: string };
    position: {
        latitude: number;
        longitude: number;
        speed_kmh: number | null;
        last_location_at: string;
        is_stale: boolean;
    };
}

interface Unavailable {
    available: false;
    message: string;
}

type LastPositionResponse = LastPosition | Unavailable;

function formatTime(iso: string): string {
    return new Date(iso).toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

/** Centres the map on the vehicle once, when its position first arrives */
function CenterOnce({ position }: { position: [number, number] }) {
    const map = useMap();
    const centred = useRef(false);

    useEffect(() => {
        if (centred.current) {
            return;
        }
        map.setView(position, 15);
        centred.current = true;
    }, [position, map]);

    return null;
}

/**
 * "Track" button for a trip row. Opens a dialog that shows only the vehicle's
 * last known position: no trail and no route stops. Hidden unless the user
 * has track-trip-vehicle.
 */
export function TripLastPositionButton({ tripId }: { tripId: number }) {
    const { auth } = usePage<SharedData>().props;
    const [open, setOpen] = useState(false);
    const [data, setData] = useState<LastPositionResponse | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (!open) {
            return;
        }

        let cancelled = false;
        const load = async () => {
            try {
                const response = await fetch(`/trips/${tripId}/vehicle-location`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const json = (await response.json()) as LastPositionResponse;
                if (!cancelled) {
                    setData(json);
                    setError(null);
                }
            } catch {
                if (!cancelled) {
                    setError('Could not load the vehicle position. Retrying.');
                }
            }
        };

        load();
        const timer = window.setInterval(load, REFRESH_MS);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [open, tripId]);

    if (!hasPermission(auth.permissions ?? [], 'track-trip-vehicle')) {
        return null;
    }

    const position = data?.available ? data : null;

    return (
        <>
            <Button
                type="button"
                variant="outline"
                size="sm"
                className="shrink-0"
                onClick={(e) => {
                    e.preventDefault();
                    e.stopPropagation();
                    setData(null);
                    setError(null);
                    setOpen(true);
                }}
            >
                <Radar className="mr-1 h-4 w-4" />
                Track
            </Button>

            <Dialog open={open} onOpenChange={setOpen}>
                <DialogContent className="sm:max-w-lg">
                    <DialogHeader>
                        <DialogTitle>Vehicle last position</DialogTitle>
                        <DialogDescription>The most recent position received for this trip's vehicle.</DialogDescription>
                    </DialogHeader>

                    {error && <p className="text-sm text-destructive">{error}</p>}

                    {!data && !error && <p className="text-sm text-muted-foreground">Loading…</p>}

                    {data && !data.available && <p className="py-4 text-sm text-muted-foreground">{data.message}</p>}

                    {position && (
                        <div className="space-y-3">
                            <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <div>
                                    <span className="font-semibold">{position.vehicle.registration_number}</span>
                                    <span className="text-muted-foreground"> · {position.vehicle.name}</span>
                                </div>
                                {position.position.is_stale ? <Badge variant="secondary">Stale</Badge> : <Badge>Live</Badge>}
                            </div>
                            <p className="text-xs text-muted-foreground">
                                {position.position.speed_kmh !== null ? `${position.position.speed_kmh} km/h · ` : ''}
                                Updated {formatTime(position.position.last_location_at)}
                            </p>

                            <div className="h-72 overflow-hidden rounded-md border">
                                <MapContainer center={DEFAULT_CENTER} zoom={12} className="h-full w-full">
                                    <TileLayer
                                        url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
                                        attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                                    />
                                    <CenterOnce position={[position.position.latitude, position.position.longitude]} />
                                    <Marker
                                        position={[position.position.latitude, position.position.longitude]}
                                        icon={vehicleIcon(position.position.is_stale, false)}
                                    >
                                        <Popup>{position.vehicle.registration_number}</Popup>
                                    </Marker>
                                </MapContainer>
                            </div>
                        </div>
                    )}
                </DialogContent>
            </Dialog>
        </>
    );
}

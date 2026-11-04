import { Badge } from '@/components/ui/badge';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import { vehicleIcon } from '@/lib/vehicle-marker';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { Radar } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { CircleMarker, MapContainer, Marker, Popup, TileLayer, Tooltip, useMap } from 'react-leaflet';

/** Refresh interval, in milliseconds */
const REFRESH_MS = 15000;

const DEFAULT_CENTER: [number, number] = [23.8103, 90.4125];

interface Stop {
    name: string;
    latitude: number;
    longitude: number;
}

interface AvailableLocation {
    available: true;
    vehicle: { registration_number: string; name: string };
    position: {
        latitude: number;
        longitude: number;
        speed_kmh: number | null;
        last_location_at: string;
        is_stale: boolean;
    };
    stops: Stop[];
}

interface UnavailableLocation {
    available: false;
    reason: string;
    message: string;
}

type TripVehicleLocation = AvailableLocation | UnavailableLocation;

function formatTime(iso: string): string {
    return new Date(iso).toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

/** Fits the map to the vehicle and its stops, once when the first position arrives */
function FitOnce({ points }: { points: [number, number][] }) {
    const map = useMap();
    const fitted = useRef(false);

    useEffect(() => {
        if (fitted.current || points.length === 0) {
            return;
        }
        map.fitBounds(L.latLngBounds(points), { padding: [30, 30], maxZoom: 15 });
        fitted.current = true;
    }, [points, map]);

    return null;
}

export function TripVehicleLocationCard({ tripId }: { tripId: number }) {
    const [data, setData] = useState<TripVehicleLocation | null>(null);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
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
                const json = (await response.json()) as TripVehicleLocation;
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
    }, [tripId]);

    const available = data?.available === true ? data : null;
    const points: [number, number][] = available
        ? [
              [available.position.latitude, available.position.longitude],
              ...available.stops.map((s) => [s.latitude, s.longitude] as [number, number]),
          ]
        : [];

    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2">
                    <Radar className="h-5 w-5" />
                    Vehicle location
                </CardTitle>
                <CardDescription>Where the trip's vehicle is now, with its route stops. Refreshes every 15 seconds.</CardDescription>
            </CardHeader>
            <CardContent className="space-y-3">
                {error && <p className="text-sm text-destructive">{error}</p>}

                {!data && !error && <p className="text-sm text-muted-foreground">Loading…</p>}

                {data && !data.available && (
                    <div className="py-6 text-center text-sm text-muted-foreground">
                        <p>{data.message}</p>
                    </div>
                )}

                {available && (
                    <>
                        <div className="flex flex-wrap items-center justify-between gap-2 text-sm">
                            <div>
                                <span className="font-semibold">{available.vehicle.registration_number}</span>
                                <span className="text-muted-foreground"> · {available.vehicle.name}</span>
                            </div>
                            {available.position.is_stale ? <Badge variant="secondary">Stale</Badge> : <Badge>Live</Badge>}
                        </div>
                        <p className="text-xs text-muted-foreground">
                            {available.position.speed_kmh !== null ? `${available.position.speed_kmh} km/h · ` : ''}
                            Updated {formatTime(available.position.last_location_at)}
                        </p>

                        <div className="h-64 overflow-hidden rounded-md border">
                            <MapContainer center={DEFAULT_CENTER} zoom={12} className="h-full w-full">
                                <TileLayer
                                    url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
                                    attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                                />
                                <FitOnce points={points} />

                                {available.stops.map((stop, index) => (
                                    <CircleMarker
                                        key={`${stop.name}-${index}`}
                                        center={[stop.latitude, stop.longitude]}
                                        radius={6}
                                        pathOptions={{ color: '#475569', fillColor: '#94a3b8', fillOpacity: 0.9, weight: 2 }}
                                    >
                                        <Tooltip>{stop.name}</Tooltip>
                                    </CircleMarker>
                                ))}

                                <Marker
                                    position={[available.position.latitude, available.position.longitude]}
                                    icon={vehicleIcon(available.position.is_stale, false)}
                                >
                                    <Popup>
                                        <div className="text-sm">
                                            <div className="font-semibold">{available.vehicle.registration_number}</div>
                                            <div>Updated {formatTime(available.position.last_location_at)}</div>
                                        </div>
                                    </Popup>
                                </Marker>
                            </MapContainer>
                        </div>
                    </>
                )}
            </CardContent>
        </Card>
    );
}

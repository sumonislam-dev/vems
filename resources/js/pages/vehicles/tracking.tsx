import { PageHeader } from '@/base-components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import { BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { useCallback, useEffect, useState } from 'react';
import { CircleMarker, MapContainer, Polyline, Popup, TileLayer, useMap } from 'react-leaflet';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Live Tracking', href: '/vehicles-tracking' }];

/** Refresh interval for the vehicle list and map, in milliseconds */
const REFRESH_MS = 15000;

/** Dhaka, used until the vehicles have positions to fit to */
const DEFAULT_CENTER: [number, number] = [23.8103, 90.4125];

interface VehiclePosition {
    id: number;
    registration_number: string;
    name: string;
    status: string | null;
    latitude: number;
    longitude: number;
    speed_kmh: number | null;
    last_location_at: string;
    is_stale: boolean;
}

interface TrailPoint {
    recorded_at: string;
    latitude: number;
    longitude: number;
    speed_kmh: number | null;
}

interface Props {
    staleAfterMinutes: number;
}

function formatTime(iso: string): string {
    return new Date(iso).toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

/** Fits the map to the vehicles once, the first time positions arrive */
function FitToVehicles({ vehicles }: { vehicles: VehiclePosition[] }) {
    const map = useMap();
    const [fitted, setFitted] = useState(false);

    useEffect(() => {
        if (fitted || vehicles.length === 0) {
            return;
        }
        map.fitBounds(L.latLngBounds(vehicles.map((v) => [v.latitude, v.longitude] as [number, number])), {
            padding: [40, 40],
            maxZoom: 15,
        });
        setFitted(true);
    }, [vehicles, map, fitted]);

    return null;
}

export default function VehicleTracking({ staleAfterMinutes }: Props) {
    const [vehicles, setVehicles] = useState<VehiclePosition[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [lastRefresh, setLastRefresh] = useState<Date | null>(null);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [trail, setTrail] = useState<TrailPoint[]>([]);

    const loadVehicles = useCallback(async () => {
        try {
            const response = await fetch('/vehicles-locations', {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
            });
            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }
            const json = (await response.json()) as { data: VehiclePosition[] };
            setVehicles(json.data);
            setError(null);
            setLastRefresh(new Date());
        } catch {
            setError('Could not load vehicle positions. Retrying.');
        } finally {
            setLoading(false);
        }
    }, []);

    useEffect(() => {
        loadVehicles();
        const timer = window.setInterval(loadVehicles, REFRESH_MS);

        return () => window.clearInterval(timer);
    }, [loadVehicles]);

    useEffect(() => {
        if (selectedId === null) {
            setTrail([]);

            return;
        }

        let cancelled = false;
        const loadTrail = async () => {
            try {
                const response = await fetch(`/vehicles-locations/${selectedId}/trail`, {
                    headers: { Accept: 'application/json' },
                    credentials: 'same-origin',
                });
                if (!response.ok) {
                    throw new Error(`HTTP ${response.status}`);
                }
                const json = (await response.json()) as { data: TrailPoint[] };
                if (!cancelled) {
                    setTrail(json.data);
                }
            } catch {
                if (!cancelled) {
                    setTrail([]);
                }
            }
        };

        loadTrail();
        const timer = window.setInterval(loadTrail, REFRESH_MS);

        return () => {
            cancelled = true;
            window.clearInterval(timer);
        };
    }, [selectedId]);

    const selected = vehicles.find((v) => v.id === selectedId) ?? null;
    const trailPositions = trail.map((p) => [p.latitude, p.longitude] as [number, number]);

    return (
        <AppSidebarLayout breadcrumbs={breadcrumbs}>
            <Head title="Live Tracking" />

            <div className="space-y-6">
                <PageHeader
                    title="Live Tracking"
                    description={`Latest position of each vehicle with a GPS tracker. Refreshes every ${REFRESH_MS / 1000} seconds. A position older than ${staleAfterMinutes} minutes is shown as stale.`}
                />

                {error && <p className="text-sm text-destructive">{error}</p>}

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="h-[560px] overflow-hidden rounded-lg border lg:col-span-2">
                        <MapContainer center={DEFAULT_CENTER} zoom={12} className="h-full w-full">
                            <TileLayer
                                url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
                                attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                            />
                            <FitToVehicles vehicles={vehicles} />

                            {selectedId !== null && trailPositions.length > 1 && (
                                <Polyline positions={trailPositions} pathOptions={{ color: '#2563eb', weight: 4, opacity: 0.7 }} />
                            )}

                            {vehicles.map((v) => (
                                <CircleMarker
                                    key={v.id}
                                    center={[v.latitude, v.longitude]}
                                    radius={v.id === selectedId ? 11 : 8}
                                    pathOptions={{
                                        color: v.is_stale ? '#6b7280' : '#16a34a',
                                        fillColor: v.is_stale ? '#9ca3af' : '#22c55e',
                                        fillOpacity: 0.9,
                                        weight: v.id === selectedId ? 3 : 2,
                                    }}
                                    eventHandlers={{ click: () => setSelectedId(v.id) }}
                                >
                                    <Popup>
                                        <div className="space-y-1 text-sm">
                                            <div className="font-semibold">{v.registration_number}</div>
                                            <div>{v.name}</div>
                                            <div>Speed: {v.speed_kmh !== null ? `${v.speed_kmh} km/h` : 'not reported'}</div>
                                            <div>Updated: {formatTime(v.last_location_at)}</div>
                                        </div>
                                    </Popup>
                                </CircleMarker>
                            ))}
                        </MapContainer>
                    </div>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                Vehicles {vehicles.length > 0 && <span className="text-muted-foreground">({vehicles.length})</span>}
                            </CardTitle>
                            {lastRefresh && (
                                <p className="text-xs text-muted-foreground">Last refreshed {lastRefresh.toLocaleTimeString('en-GB')}</p>
                            )}
                        </CardHeader>
                        <CardContent className="space-y-3">
                            {loading && <p className="text-sm text-muted-foreground">Loading positions…</p>}

                            {!loading && vehicles.length === 0 && (
                                <p className="text-sm text-muted-foreground">
                                    No vehicle has a position yet. Positions appear once the GPS tracker feed is connected.
                                </p>
                            )}

                            <ul className="space-y-2">
                                {vehicles.map((v) => (
                                    <li key={v.id}>
                                        <button
                                            type="button"
                                            onClick={() => setSelectedId(v.id === selectedId ? null : v.id)}
                                            className={`w-full rounded-md border p-3 text-left transition hover:bg-accent ${
                                                v.id === selectedId ? 'border-primary bg-accent' : ''
                                            }`}
                                        >
                                            <div className="flex items-center justify-between gap-2">
                                                <span className="font-medium">{v.registration_number}</span>
                                                {v.is_stale ? (
                                                    <Badge variant="secondary">Stale</Badge>
                                                ) : (
                                                    <Badge>Live</Badge>
                                                )}
                                            </div>
                                            <div className="text-xs text-muted-foreground">{v.name}</div>
                                            <div className="mt-1 text-xs text-muted-foreground">
                                                {v.speed_kmh !== null ? `${v.speed_kmh} km/h · ` : ''}
                                                {formatTime(v.last_location_at)}
                                            </div>
                                        </button>
                                    </li>
                                ))}
                            </ul>

                            {selected && (
                                <div className="space-y-2 border-t pt-3 text-sm">
                                    <p>
                                        Trail for <strong>{selected.registration_number}</strong>: last 60 minutes
                                        {trailPositions.length > 0 ? ` (${trailPositions.length} points)` : ' (no points yet)'}.
                                    </p>
                                    <Button variant="outline" size="sm" onClick={() => setSelectedId(null)}>
                                        Clear selection
                                    </Button>
                                </div>
                            )}
                        </CardContent>
                    </Card>
                </div>
            </div>
        </AppSidebarLayout>
    );
}

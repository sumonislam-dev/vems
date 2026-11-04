import { PageHeader } from '@/base-components/page-header';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppSidebarLayout from '@/layouts/app/app-sidebar-layout';
import { BreadcrumbItem } from '@/types';
import { Head } from '@inertiajs/react';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { useCallback, useEffect, useMemo, useState } from 'react';
import { MapContainer, Marker, Polyline, Popup, TileLayer, useMap } from 'react-leaflet';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Live Tracking', href: '/vehicles-tracking' }];

/** Refresh interval for the vehicle list and map, in milliseconds */
const REFRESH_MS = 15000;

/** Dhaka, used until the vehicles have positions to fit to */
const DEFAULT_CENTER: [number, number] = [23.8103, 90.4125];

/** Marker colours: live green, stale amber, and a blue ring for the selected vehicle */
const LIVE_COLOUR = '#16a34a';
const STALE_COLOUR = '#f59e0b';
const SELECTED_RING = '#2563eb';

interface VehiclePosition {
    id: number;
    registration_number: string;
    name: string;
    status: string | null;
    zone_id: number | null;
    zone: string | null;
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

interface ZoneOption {
    id: number;
    name: string;
}

interface Props {
    staleAfterMinutes: number;
    zones: ZoneOption[];
}

type StatusFilter = 'all' | 'live' | 'stale';

function formatTime(iso: string): string {
    return new Date(iso).toLocaleString('en-GB', {
        day: '2-digit',
        month: 'short',
        hour: '2-digit',
        minute: '2-digit',
        second: '2-digit',
    });
}

/**
 * A car-shaped marker (the lucide "car" outline) on a coloured disc. Its colour
 * shows whether the position is recent; the blue ring marks the selected vehicle.
 */
function vehicleIcon(isStale: boolean, isSelected: boolean): L.DivIcon {
    const background = isStale ? STALE_COLOUR : LIVE_COLOUR;
    const ring = isSelected ? `0 0 0 3px #fff, 0 0 0 6px ${SELECTED_RING}` : '0 1px 4px rgba(0,0,0,0.4)';

    return L.divIcon({
        className: '',
        iconSize: [36, 36],
        iconAnchor: [18, 18],
        popupAnchor: [0, -18],
        html: `<div style="width:36px;height:36px;border-radius:9999px;background:${background};box-shadow:${ring};display:flex;align-items:center;justify-content:center;">
            <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M19 17h2c.6 0 1-.4 1-1v-3c0-.9-.7-1.7-1.5-1.9C18.7 10.6 16 10 16 10s-1.3-1.4-2.2-2.3c-.5-.4-1.1-.7-1.8-.7H5c-.6 0-1.1.4-1.4.9l-1.4 2.9A3.7 3.7 0 0 0 2 12v4c0 .6.4 1 1 1h2"/>
                <circle cx="7" cy="17" r="2"/><path d="M9 17h6"/><circle cx="17" cy="17" r="2"/>
            </svg>
        </div>`,
    });
}

/** Fits the map to the given vehicles whenever the set changes (e.g. after a filter) */
function FitToVehicles({ vehicles, fitKey }: { vehicles: VehiclePosition[]; fitKey: string }) {
    const map = useMap();

    useEffect(() => {
        if (vehicles.length === 0) {
            return;
        }
        map.fitBounds(L.latLngBounds(vehicles.map((v) => [v.latitude, v.longitude] as [number, number])), {
            padding: [40, 40],
            maxZoom: 15,
        });
        // Only refit when the filter changes, not on every 15-second refresh
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [fitKey]);

    return null;
}

export default function VehicleTracking({ staleAfterMinutes, zones }: Props) {
    const [vehicles, setVehicles] = useState<VehiclePosition[]>([]);
    const [loading, setLoading] = useState(true);
    const [error, setError] = useState<string | null>(null);
    const [lastRefresh, setLastRefresh] = useState<Date | null>(null);
    const [selectedId, setSelectedId] = useState<number | null>(null);
    const [trail, setTrail] = useState<TrailPoint[]>([]);

    const [search, setSearch] = useState('');
    const [zoneFilter, setZoneFilter] = useState<string>('all');
    const [statusFilter, setStatusFilter] = useState<StatusFilter>('all');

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

    const filtered = useMemo(() => {
        const term = search.trim().toLowerCase();

        return vehicles.filter((v) => {
            if (zoneFilter !== 'all' && String(v.zone_id) !== zoneFilter) {
                return false;
            }
            if (statusFilter === 'live' && v.is_stale) {
                return false;
            }
            if (statusFilter === 'stale' && !v.is_stale) {
                return false;
            }
            if (term && !`${v.registration_number} ${v.name}`.toLowerCase().includes(term)) {
                return false;
            }

            return true;
        });
    }, [vehicles, search, zoneFilter, statusFilter]);

    const filtersActive = search.trim() !== '' || zoneFilter !== 'all' || statusFilter !== 'all';
    const fitKey = `${zoneFilter}|${statusFilter}|${search.trim().toLowerCase()}|${filtered.map((v) => v.id).join(',')}`;

    const selected = vehicles.find((v) => v.id === selectedId) ?? null;
    const trailPositions = trail.map((p) => [p.latitude, p.longitude] as [number, number]);

    const clearFilters = () => {
        setSearch('');
        setZoneFilter('all');
        setStatusFilter('all');
    };

    return (
        <AppSidebarLayout breadcrumbs={breadcrumbs}>
            <Head title="Live Tracking" />

            <div className="space-y-6">
                <PageHeader
                    title="Live Tracking"
                    description={`Latest position of each vehicle with a GPS tracker. Refreshes every ${REFRESH_MS / 1000} seconds. A position older than ${staleAfterMinutes} minutes is shown as stale.`}
                />

                <div className="flex flex-wrap items-end gap-3">
                    <div className="min-w-[200px] flex-1">
                        <Input
                            placeholder="Search registration or vehicle"
                            value={search}
                            onChange={(e) => setSearch(e.target.value)}
                        />
                    </div>

                    <div className="w-44">
                        <Select value={zoneFilter} onValueChange={setZoneFilter}>
                            <SelectTrigger>
                                <SelectValue placeholder="All zones" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">All zones</SelectItem>
                                {zones.map((z) => (
                                    <SelectItem key={z.id} value={String(z.id)}>
                                        {z.name}
                                    </SelectItem>
                                ))}
                            </SelectContent>
                        </Select>
                    </div>

                    <div className="w-40">
                        <Select value={statusFilter} onValueChange={(v) => setStatusFilter(v as StatusFilter)}>
                            <SelectTrigger>
                                <SelectValue placeholder="All" />
                            </SelectTrigger>
                            <SelectContent>
                                <SelectItem value="all">All positions</SelectItem>
                                <SelectItem value="live">Live only</SelectItem>
                                <SelectItem value="stale">Stale only</SelectItem>
                            </SelectContent>
                        </Select>
                    </div>

                    {filtersActive && (
                        <Button variant="outline" onClick={clearFilters}>
                            Clear filters
                        </Button>
                    )}
                </div>

                {error && <p className="text-sm text-destructive">{error}</p>}

                <div className="grid gap-6 lg:grid-cols-3">
                    <div className="h-[560px] overflow-hidden rounded-lg border lg:col-span-2">
                        <MapContainer center={DEFAULT_CENTER} zoom={12} className="h-full w-full">
                            <TileLayer
                                url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
                                attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                            />
                            <FitToVehicles vehicles={filtered} fitKey={fitKey} />

                            {selectedId !== null && trailPositions.length > 1 && (
                                <Polyline positions={trailPositions} pathOptions={{ color: '#2563eb', weight: 4, opacity: 0.7 }} />
                            )}

                            {filtered.map((v) => (
                                <Marker
                                    key={v.id}
                                    position={[v.latitude, v.longitude]}
                                    icon={vehicleIcon(v.is_stale, v.id === selectedId)}
                                    eventHandlers={{ click: () => setSelectedId(v.id) }}
                                >
                                    <Popup>
                                        <div className="space-y-1 text-sm">
                                            <div className="font-semibold">{v.registration_number}</div>
                                            <div>{v.name}</div>
                                            {v.zone && <div>Zone: {v.zone}</div>}
                                            <div>Speed: {v.speed_kmh !== null ? `${v.speed_kmh} km/h` : 'not reported'}</div>
                                            <div>Updated: {formatTime(v.last_location_at)}</div>
                                        </div>
                                    </Popup>
                                </Marker>
                            ))}
                        </MapContainer>
                    </div>

                    <Card>
                        <CardHeader>
                            <CardTitle>
                                Vehicles{' '}
                                <span className="text-muted-foreground">
                                    ({filtered.length}
                                    {filtered.length !== vehicles.length ? ` of ${vehicles.length}` : ''})
                                </span>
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

                            {!loading && vehicles.length > 0 && filtered.length === 0 && (
                                <p className="text-sm text-muted-foreground">No vehicle matches these filters.</p>
                            )}

                            <ul className="max-h-[440px] space-y-2 overflow-y-auto">
                                {filtered.map((v) => (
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
                                                {v.is_stale ? <Badge variant="secondary">Stale</Badge> : <Badge>Live</Badge>}
                                            </div>
                                            <div className="text-xs text-muted-foreground">
                                                {v.name}
                                                {v.zone ? ` · ${v.zone}` : ''}
                                            </div>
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

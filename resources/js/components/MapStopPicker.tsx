import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardHeader, CardTitle } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Marker as GMarker, GoogleMap, InfoWindow, useJsApiLoader } from '@react-google-maps/api';
import L from 'leaflet';
import 'leaflet/dist/leaflet.css';
import { MapPin, Navigation, Plus, Search, X } from 'lucide-react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { MapContainer, Marker, Popup, TileLayer, useMapEvents } from 'react-leaflet';

// Fix for default markers in React-Leaflet
// @ts-expect-error - Leaflet marker icon fix
delete L.Icon.Default.prototype._getIconUrl;
L.Icon.Default.mergeOptions({
    iconRetinaUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-icon-2x.png',
    iconUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-icon.png',
    shadowUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-shadow.png',
});

// Region the map is fixed to, and which map provider renders it — controlled
// from .env (VITE_MAP_*) rather than hardcoded, so deploying this app for a
// different country/provider only means changing .env, not this file. Falls
// back to the current Bangladesh/OSM values if a var is unset.
function envNumber(value: string | undefined, fallback: number): number {
    const parsed = Number(value);
    return Number.isFinite(parsed) ? parsed : fallback;
}

const MAP_COUNTRY_CODE = import.meta.env.VITE_MAP_COUNTRY_CODE || 'bd';
const MAP_DEFAULT_CENTER: [number, number] = [
    envNumber(import.meta.env.VITE_MAP_DEFAULT_LAT, 23.8103),
    envNumber(import.meta.env.VITE_MAP_DEFAULT_LNG, 90.4125),
];
const MAP_DEFAULT_ZOOM = envNumber(import.meta.env.VITE_MAP_DEFAULT_ZOOM, 10);
const MAP_MIN_ZOOM = envNumber(import.meta.env.VITE_MAP_MIN_ZOOM, 6);
const MAP_BOUNDS_SOUTH = envNumber(import.meta.env.VITE_MAP_BOUNDS_SOUTH, 20.3);
const MAP_BOUNDS_WEST = envNumber(import.meta.env.VITE_MAP_BOUNDS_WEST, 87.8);
const MAP_BOUNDS_NORTH = envNumber(import.meta.env.VITE_MAP_BOUNDS_NORTH, 26.9);
const MAP_BOUNDS_EAST = envNumber(import.meta.env.VITE_MAP_BOUNDS_EAST, 92.9);

// Keeps the map from panning/zooming out to anywhere outside the region above
// — applied to the map view itself (padded slightly beyond the border in the
// default Bangladesh values).
const MAP_BOUNDS: L.LatLngBoundsExpression = [
    [MAP_BOUNDS_SOUTH, MAP_BOUNDS_WEST],
    [MAP_BOUNDS_NORTH, MAP_BOUNDS_EAST],
];

// "osm" (default, free, no key) or "google" (needs a billed Google Cloud
// project + API key). Falls back to OSM if "google" is picked without a key
// so a misconfigured .env never produces a blank/broken map.
const GOOGLE_MAPS_API_KEY = import.meta.env.VITE_GOOGLE_MAPS_API_KEY || '';
const MAP_PROVIDER = (import.meta.env.VITE_MAP_PROVIDER || 'osm').toLowerCase();
const USE_GOOGLE_MAPS = MAP_PROVIDER === 'google' && GOOGLE_MAPS_API_KEY.length > 0;

if (MAP_PROVIDER === 'google' && !GOOGLE_MAPS_API_KEY && import.meta.env.DEV) {
    console.warn(
        'VITE_MAP_PROVIDER is "google" but VITE_GOOGLE_MAPS_API_KEY is empty — falling back to the free OpenStreetMap map. Set the key in .env to actually use Google Maps.',
    );
}

// Stable reference required by @react-google-maps/api — a new array literal
// on every render would make it reload the Google Maps script repeatedly.
const GOOGLE_MAP_LIBRARIES: 'places'[] = ['places'];

// Custom icon for route stops
const stopIcon = new L.Icon({
    iconUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-icon.png',
    iconRetinaUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-icon-2x.png',
    shadowUrl: 'https://cdnjs.cloudflare.com/ajax/libs/leaflet/1.7.1/images/marker-shadow.png',
    iconSize: [25, 41],
    iconAnchor: [12, 41],
    popupAnchor: [1, -34],
    shadowSize: [41, 41],
});

const NEW_STOP_ICON_URL =
    'data:image/svg+xml;base64,' +
    btoa(`
    <svg xmlns="http://www.w3.org/2000/svg" width="25" height="41" viewBox="0 0 25 41">
        <path fill="#ef4444" stroke="#dc2626" stroke-width="1" d="M12.5 0C5.6 0 0 5.6 0 12.5c0 6.9 12.5 28.5 12.5 28.5S25 19.4 25 12.5C25 5.6 19.4 0 12.5 0z"/>
        <circle fill="#ffffff" cx="12.5" cy="12.5" r="4"/>
    </svg>
`);

const USER_LOCATION_ICON_URL =
    'data:image/svg+xml;base64,' +
    btoa(`
    <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 20 20">
        <circle fill="#3b82f6" cx="10" cy="10" r="8" stroke="#ffffff" stroke-width="2"/>
        <circle fill="#ffffff" cx="10" cy="10" r="3"/>
    </svg>
`);

// Custom icon for new stop location (Leaflet)
const newStopIcon = new L.Icon({
    iconUrl: NEW_STOP_ICON_URL,
    iconSize: [25, 41],
    iconAnchor: [12, 41],
    popupAnchor: [1, -34],
});

interface Stop {
    id: number;
    name: string;
    address: string;
    latitude: number | null;
    longitude: number | null;
}

interface MapStopPickerProps {
    stops: Stop[];
    selectedStops: Array<{
        stop_id: number;
        order: number;
        stop?: Stop;
    }>;
    onStopSelect: (stop: Stop) => void;
    /** Called once the user confirms a new stop; return false (or resolve to false) to keep the form open, e.g. when saving failed */
    onCreateStop: (stopData: NewStopData) => void | boolean | Promise<void | boolean>;
    /** Label of the button in a saved stop's popup that picks it (default "Add to Route") */
    selectLabel?: string;
    /**
     * Draw markers only for selectedStops (e.g. this route's stops) instead of
     * every saved stop. Saved stops can still be found with the search; a stop
     * picked there is shown while the user looks at it.
     */
    onlySelectedStops?: boolean;
    className?: string;
}

type NewStopData = { name: string; address: string; latitude: number; longitude: number };
type LatLng = { lat: number; lng: number };

// A geocoding search result, normalized across providers. Nominatim resolves
// lat/lon up front; Google Places only returns a place_id from autocomplete,
// so lat/lon are resolved lazily (via Place Details) when the result is
// selected — see GoogleStopMap's handleSelectGeocodingResult.
interface GeocodingResult {
    display_name: string;
    place_id: string;
    lat?: string;
    lon?: string;
}

// ---------------------------------------------------------------------------
// Shared, provider-agnostic pieces
// ---------------------------------------------------------------------------

function MapControls({ isCreatingStop, onToggleCreate, onLocate }: { isCreatingStop: boolean; onToggleCreate: () => void; onLocate: () => void }) {
    return (
        <div className="flex flex-wrap gap-2">
            <Button type="button" variant={isCreatingStop ? 'destructive' : 'outline'} onClick={onToggleCreate} className="flex items-center gap-2">
                <Plus className="h-4 w-4" />
                {isCreatingStop ? 'Cancel Creation' : 'Create New Stop'}
            </Button>

            <Button type="button" variant="outline" onClick={onLocate} className="flex items-center gap-2">
                <Navigation className="h-4 w-4" />
                My Location
            </Button>
        </div>
    );
}

const coordsLabel = (position: LatLng) => `${position.lat.toFixed(6)}, ${position.lng.toFixed(6)}`;
const COORDS_ADDRESS = /^-?\d+(\.\d+)?, -?\d+(\.\d+)?$/;

/**
 * A new stop waiting for the user to confirm it: a red marker on the map plus
 * an editable name and address. A search result or a map click only fills
 * this in; nothing reaches onCreateStop until the user presses Confirm.
 */
function useNewStopDraft(onCreateStop: MapStopPickerProps['onCreateStop']) {
    const [isCreatingStop, setIsCreatingStop] = useState(false);
    const [position, setPosition] = useState<LatLng | null>(null);
    const [name, setName] = useState('');
    const [address, setAddress] = useState('');
    const [saving, setSaving] = useState(false);

    const reset = useCallback(() => {
        setIsCreatingStop(false);
        setPosition(null);
        setName('');
        setAddress('');
    }, []);

    /** Show a found place on the map for the user to check */
    const preview = useCallback((at: LatLng, placeName: string, placeAddress: string) => {
        setIsCreatingStop(true);
        setPosition(at);
        setName(placeName);
        setAddress(placeAddress);
    }, []);

    /** Put the marker where the user clicked (any click on the map starts a draft); a typed or searched address is kept */
    const moveTo = useCallback((at: LatLng) => {
        setIsCreatingStop(true);
        setPosition(at);
        setAddress((current) => (!current.trim() || COORDS_ADDRESS.test(current.trim()) ? coordsLabel(at) : current));
    }, []);

    const confirm = async () => {
        if (!position || !name.trim() || saving) {
            return;
        }

        setSaving(true);
        try {
            const result = await onCreateStop({
                name: name.trim(),
                address: address.trim() || coordsLabel(position),
                latitude: position.lat,
                longitude: position.lng,
            });
            if (result !== false) {
                reset();
            }
        } finally {
            setSaving(false);
        }
    };

    const toggle = () => (isCreatingStop ? reset() : setIsCreatingStop(true));

    return { isCreatingStop, position, name, address, saving, setName, setAddress, reset, preview, moveTo, confirm, toggle };
}

function CreateStopForm({ draft }: { draft: ReturnType<typeof useNewStopDraft> }) {
    return (
        <Card>
            <CardHeader>
                <CardTitle className="flex items-center gap-2 text-sm">
                    <MapPin className="h-4 w-4 text-red-500" />
                    New Stop
                </CardTitle>
            </CardHeader>
            <CardContent className="space-y-3">
                <p className="text-sm text-muted-foreground">
                    {draft.position
                        ? 'Check the red marker on the map. Click the map to move it if it is not quite right, then confirm.'
                        : 'Click on the map, or search above, to pick the location for your new stop.'}
                </p>

                {draft.position && (
                    <div className="space-y-3">
                        <div>
                            <label htmlFor="new_stop_name" className="text-sm font-medium">
                                Stop Name
                            </label>
                            <Input
                                id="new_stop_name"
                                name="new_stop_name"
                                value={draft.name}
                                onChange={(e) => draft.setName(e.target.value)}
                                placeholder="Enter stop name"
                                className="mt-1"
                            />
                        </div>

                        <div>
                            <label htmlFor="new_stop_address" className="text-sm font-medium">
                                Address
                            </label>
                            <Input
                                id="new_stop_address"
                                name="new_stop_address"
                                value={draft.address}
                                onChange={(e) => draft.setAddress(e.target.value)}
                                placeholder="Enter address (optional)"
                                className="mt-1"
                            />
                        </div>

                        <p className="text-xs text-muted-foreground">Location: {coordsLabel(draft.position)}</p>

                        <div className="flex gap-2">
                            <Button type="button" onClick={draft.confirm} disabled={!draft.name.trim() || draft.saving} className="flex-1">
                                {draft.saving ? 'Saving...' : 'Confirm Stop'}
                            </Button>
                            <Button type="button" variant="outline" onClick={draft.reset} disabled={draft.saving}>
                                Cancel
                            </Button>
                        </div>
                    </div>
                )}
            </CardContent>
        </Card>
    );
}

function isStopSelectedIn(selectedStops: MapStopPickerProps['selectedStops'], stopId: number) {
    return selectedStops.some((selected) => selected.stop_id === stopId);
}

function getStopOrderIn(selectedStops: MapStopPickerProps['selectedStops'], stopId: number) {
    return selectedStops.find((selected) => selected.stop_id === stopId)?.order;
}

/** The saved stops that get a marker: all, or only the selected ones plus the one being looked at */
function stopsOnMap(stops: Stop[], selectedStops: MapStopPickerProps['selectedStops'], onlySelected: boolean, focusedStopId: number | null) {
    return stops.filter(
        (stop) =>
            stop.latitude !== null &&
            stop.longitude !== null &&
            (!onlySelected || stop.id === focusedStopId || isStopSelectedIn(selectedStops, stop.id)),
    );
}

/** Middle of the stops shown, or the region's default centre when there are none */
function centreOf(stops: Stop[]): [number, number] {
    if (stops.length === 0) {
        return MAP_DEFAULT_CENTER;
    }

    const lat = stops.reduce((sum, stop) => sum + (stop.latitude || 0), 0) / stops.length;
    const lng = stops.reduce((sum, stop) => sum + (stop.longitude || 0), 0) / stops.length;
    return [lat, lng];
}

// Search box shared by both providers: filters saved stops locally, and
// delegates the free-text geocoding search to whichever provider is active
// via `searchGeocoding`.
function LocationSearch({
    stops,
    selectedStops,
    searchGeocoding,
    onSelectStop,
    onSelectGeocodingResult,
}: {
    stops: Stop[];
    selectedStops: MapStopPickerProps['selectedStops'];
    searchGeocoding: (query: string) => Promise<GeocodingResult[]>;
    onSelectStop: (stop: Stop) => void;
    onSelectGeocodingResult: (result: GeocodingResult) => void;
}) {
    const [searchQuery, setSearchQuery] = useState('');
    const [searchResults, setSearchResults] = useState<GeocodingResult[]>([]);
    const [savedStopResults, setSavedStopResults] = useState<Stop[]>([]);
    const [isSearching, setIsSearching] = useState(false);
    const [showSearchResults, setShowSearchResults] = useState(false);
    const searchRef = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const handleClickOutside = (event: MouseEvent) => {
            if (searchRef.current && !searchRef.current.contains(event.target as Node)) {
                setShowSearchResults(false);
            }
        };

        document.addEventListener('mousedown', handleClickOutside);
        return () => {
            document.removeEventListener('mousedown', handleClickOutside);
        };
    }, []);

    const runSearch = useCallback(
        async (query: string) => {
            if (!query.trim() || query.length < 2) {
                setSearchResults([]);
                setSavedStopResults([]);
                setShowSearchResults(false);
                return;
            }

            setIsSearching(true);
            try {
                const filteredStops = stops
                    .filter(
                        (stop) => stop.name.toLowerCase().includes(query.toLowerCase()) || stop.address.toLowerCase().includes(query.toLowerCase()),
                    )
                    .slice(0, 5);

                setSavedStopResults(filteredStops);

                let geocodingResults: GeocodingResult[] = [];
                if (query.length >= 3) {
                    geocodingResults = await searchGeocoding(query);
                }

                setSearchResults(geocodingResults);
                setShowSearchResults(filteredStops.length > 0 || geocodingResults.length > 0);
            } catch (error) {
                console.error('Error searching location:', error);
            } finally {
                setIsSearching(false);
            }
        },
        [stops, searchGeocoding],
    );

    const handleSearchChange = useCallback(
        (query: string) => {
            setSearchQuery(query);
            const timeoutId = setTimeout(() => {
                runSearch(query);
            }, 300);
            return () => clearTimeout(timeoutId);
        },
        [runSearch],
    );

    const handleGeocodingSelect = (result: GeocodingResult) => {
        onSelectGeocodingResult(result);
        setShowSearchResults(false);
        setSearchQuery('');
    };

    const handleSavedStopSelect = (stop: Stop) => {
        onSelectStop(stop);
        setShowSearchResults(false);
        setSearchQuery('');
    };

    return (
        <div className="relative z-[1100]" ref={searchRef}>
            <div className="relative">
                <Search className="absolute top-1/2 left-3 h-4 w-4 -translate-y-1/2 transform text-muted-foreground" />
                <Input
                    id="map_location_search"
                    name="map_location_search"
                    aria-label="Search for a location"
                    value={searchQuery}
                    onChange={(e) => handleSearchChange(e.target.value)}
                    placeholder="Search for a location, or click the map..."
                    className="pr-10 pl-10"
                />
                {searchQuery && (
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        onClick={() => {
                            setSearchQuery('');
                            setSearchResults([]);
                            setSavedStopResults([]);
                            setShowSearchResults(false);
                        }}
                        className="absolute top-1/2 right-1 h-8 w-8 -translate-y-1/2 transform p-0"
                    >
                        <X className="h-4 w-4" />
                    </Button>
                )}
            </div>

            {showSearchResults && (
                <Card className="absolute z-[1200] mt-1 max-h-60 w-full overflow-auto border shadow-lg">
                    <CardContent className="p-0">
                        {savedStopResults.length > 0 && (
                            <>
                                <div className="border-b bg-muted/50 px-3 py-2 text-xs font-medium text-muted-foreground">Saved Stops</div>
                                {savedStopResults.map((stop) => (
                                    <button
                                        type="button"
                                        key={`saved-${stop.id}`}
                                        onClick={() => handleSavedStopSelect(stop)}
                                        className="flex w-full items-start gap-3 border-b px-4 py-3 text-left transition-colors last:border-b-0 hover:bg-muted"
                                    >
                                        <MapPin className="mt-0.5 h-4 w-4 flex-shrink-0 text-blue-600" />
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-medium">{stop.name}</div>
                                            <div className="truncate text-xs text-muted-foreground">{stop.address}</div>
                                        </div>
                                        {isStopSelectedIn(selectedStops, stop.id) && (
                                            <Badge variant="secondary" className="text-xs">
                                                Selected
                                            </Badge>
                                        )}
                                    </button>
                                ))}
                            </>
                        )}

                        {searchResults.length > 0 && (
                            <>
                                <div className="border-b bg-muted/50 px-3 py-2 text-xs font-medium text-muted-foreground">
                                    Map Locations (click to see it on the map)
                                </div>
                                {searchResults.map((result) => (
                                    <button
                                        type="button"
                                        key={`geocoding-${result.place_id}`}
                                        onClick={() => handleGeocodingSelect(result)}
                                        className="flex w-full items-start gap-3 border-b px-4 py-3 text-left transition-colors last:border-b-0 hover:bg-muted"
                                    >
                                        <Plus className="mt-0.5 h-4 w-4 flex-shrink-0 text-green-600" />
                                        <div className="min-w-0 flex-1">
                                            <div className="truncate text-sm font-medium">{result.display_name.split(',')[0].trim()}</div>
                                            <div className="truncate text-xs text-muted-foreground">{result.display_name}</div>
                                            <div className="mt-1 text-xs text-green-600">Click to check it on the map before adding</div>
                                        </div>
                                    </button>
                                ))}
                            </>
                        )}

                        {savedStopResults.length === 0 && searchResults.length === 0 && (
                            <div className="px-4 py-3 text-center text-sm text-muted-foreground">No locations found</div>
                        )}
                    </CardContent>
                </Card>
            )}

            {isSearching && (
                <div className="absolute top-1/2 right-10 z-[1300] -translate-y-1/2 transform">
                    <div className="h-4 w-4 animate-spin rounded-full border-b-2 border-primary"></div>
                </div>
            )}
        </div>
    );
}

// Component to handle Leaflet map clicks
function MapClickHandler({ onMapClick }: { onMapClick: (lat: number, lng: number) => void }) {
    useMapEvents({
        click(e) {
            onMapClick(e.latlng.lat, e.latlng.lng);
        },
    });
    return null;
}

// ---------------------------------------------------------------------------
// OpenStreetMap / Leaflet implementation (default, free, no API key)
// ---------------------------------------------------------------------------

function LeafletStopMap({
    stops,
    selectedStops,
    onStopSelect,
    onCreateStop,
    selectLabel = 'Add to Route',
    onlySelectedStops = false,
    className = '',
}: MapStopPickerProps) {
    const draft = useNewStopDraft(onCreateStop);
    const { isCreatingStop, moveTo } = draft;
    const [userLocation, setUserLocation] = useState<{ lat: number; lng: number } | null>(null);
    const mapRef = useRef<L.Map | null>(null);
    // Saved stops' markers, so a stop picked in the search can open its popup
    const markerRefs = useRef<Record<number, L.Marker | null>>({});
    // The saved stop picked in the search (n changes on every pick, to reopen its popup)
    const [focusedStop, setFocusedStop] = useState<{ id: number; n: number } | null>(null);
    const visibleStops = stopsOnMap(stops, selectedStops, onlySelectedStops, focusedStop?.id ?? null);

    // Its marker may only appear on this render, so open the popup afterwards
    useEffect(() => {
        if (focusedStop) {
            markerRefs.current[focusedStop.id]?.openPopup();
        }
    }, [focusedStop]);

    const getCurrentLocation = useCallback(() => {
        if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const { latitude, longitude } = position.coords;
                    setUserLocation({ lat: latitude, lng: longitude });
                    if (mapRef.current) {
                        mapRef.current.setView([latitude, longitude], 13);
                    }
                },
                (error) => {
                    console.error('Error getting location:', error);
                },
            );
        }
    }, []);

    // Bias/restrict results to the configured region (see VITE_MAP_* above):
    // countrycodes hard-filters by country, viewbox further prioritizes
    // results within its bounding box (bounded=0 keeps it as a bias, not a
    // hard cutoff). Routed through our own backend (GeocodingController)
    // rather than calling Nominatim directly from the browser — Nominatim's
    // public instance requires a proper identifying User-Agent (which a
    // browser can't set) and a strict 1 req/sec limit that many real users
    // sharing one office IP can easily exceed, which made this fail
    // unpredictably with "Failed to fetch" for everyone on that network.
    const searchGeocoding = useCallback(async (query: string): Promise<GeocodingResult[]> => {
        const response = await fetch(
            `/api/geocoding/search?q=${encodeURIComponent(query)}&countrycodes=${MAP_COUNTRY_CODE}&viewbox=${MAP_BOUNDS_WEST},${MAP_BOUNDS_NORTH},${MAP_BOUNDS_EAST},${MAP_BOUNDS_SOUTH}`,
        );

        if (!response.ok) {
            return [];
        }

        const rawResults = await response.json();
        return rawResults.map((result: { display_name: string; lat: string; lon: string; place_id: string }) => ({
            display_name: result.display_name,
            lat: result.lat,
            lon: result.lon,
            place_id: result.place_id,
        }));
    }, []);

    const handleSelectGeocodingResult = (result: GeocodingResult) => {
        if (!result.lat || !result.lon) {
            return;
        }
        const lat = parseFloat(result.lat);
        const lng = parseFloat(result.lon);

        if (mapRef.current) {
            mapRef.current.setView([lat, lng], 15);
        }

        // Show it for the user to check; it's added only when they confirm
        draft.preview({ lat, lng }, result.display_name.split(',')[0].trim(), result.display_name);
    };

    // Centre a saved stop and open its popup; its select button (selectLabel) picks it
    const handleSelectStop = (stop: Stop) => {
        if (stop.latitude === null || stop.longitude === null || !mapRef.current) {
            onStopSelect(stop); // nowhere to show it on the map
            return;
        }

        draft.reset();
        mapRef.current.setView([stop.latitude, stop.longitude], 15);
        setFocusedStop((current) => ({ id: stop.id, n: (current?.n ?? 0) + 1 }));
    };

    // Any click on the map drops (or moves) the marker for a new stop
    const handleMapClick = useCallback((lat: number, lng: number) => moveTo({ lat, lng }), [moveTo]);

    return (
        <div className={`space-y-4 ${className}`}>
            <MapControls isCreatingStop={isCreatingStop} onToggleCreate={draft.toggle} onLocate={getCurrentLocation} />

            <LocationSearch
                stops={stops}
                selectedStops={selectedStops}
                searchGeocoding={searchGeocoding}
                onSelectStop={handleSelectStop}
                onSelectGeocodingResult={handleSelectGeocodingResult}
            />

            {isCreatingStop && <CreateStopForm draft={draft} />}

            <div className="h-96 overflow-hidden rounded-lg border">
                <MapContainer
                    center={centreOf(visibleStops)}
                    zoom={MAP_DEFAULT_ZOOM}
                    minZoom={MAP_MIN_ZOOM}
                    maxBounds={MAP_BOUNDS}
                    maxBoundsViscosity={1.0}
                    className="h-full w-full"
                    ref={mapRef}
                >
                    <TileLayer
                        url="https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png"
                        attribution='&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors'
                    />

                    <MapClickHandler onMapClick={handleMapClick} />

                    {visibleStops.map((stop) => (
                        <Marker
                            key={stop.id}
                            position={[stop.latitude!, stop.longitude!]}
                            icon={stopIcon}
                            ref={(marker) => {
                                markerRefs.current[stop.id] = marker;
                            }}
                            eventHandlers={{
                                // A stop opened from the search leaves the map again when its popup closes
                                popupclose: () => setFocusedStop((current) => (current?.id === stop.id ? null : current)),
                            }}
                        >
                            <Popup>
                                <div className="p-2">
                                    <h3 className="font-semibold">{stop.name}</h3>
                                    <p className="text-sm text-gray-600">{stop.address}</p>
                                    {isStopSelectedIn(selectedStops, stop.id) && (
                                        <Badge variant="secondary" className="mt-2">
                                            Order: {getStopOrderIn(selectedStops, stop.id)}
                                        </Badge>
                                    )}
                                    {!isStopSelectedIn(selectedStops, stop.id) && (
                                        <Button type="button" size="sm" className="mt-2 w-full" onClick={() => onStopSelect(stop)}>
                                            {selectLabel}
                                        </Button>
                                    )}
                                </div>
                            </Popup>
                        </Marker>
                    ))}

                    {draft.position && (
                        <Marker position={[draft.position.lat, draft.position.lng]} icon={newStopIcon}>
                            <Popup>
                                <div className="p-2">
                                    <h3 className="font-semibold text-red-600">{draft.name || 'New Stop Location'}</h3>
                                    <p className="text-sm text-gray-600">{draft.address || coordsLabel(draft.position)}</p>
                                </div>
                            </Popup>
                        </Marker>
                    )}

                    {userLocation && (
                        <Marker
                            position={[userLocation.lat, userLocation.lng]}
                            icon={
                                new L.Icon({
                                    iconUrl: USER_LOCATION_ICON_URL,
                                    iconSize: [20, 20],
                                    iconAnchor: [10, 10],
                                })
                            }
                        >
                            <Popup>
                                <div className="p-2">
                                    <h3 className="font-semibold text-blue-600">Your Location</h3>
                                </div>
                            </Popup>
                        </Marker>
                    )}
                </MapContainer>
            </div>
        </div>
    );
}

// ---------------------------------------------------------------------------
// Google Maps implementation (opt-in via VITE_MAP_PROVIDER=google + an API
// key with the Maps JavaScript API and Places API enabled on a billed
// Google Cloud project)
// ---------------------------------------------------------------------------

const googleMapOptions: google.maps.MapOptions = {
    minZoom: MAP_MIN_ZOOM,
    streetViewControl: false,
    mapTypeControl: false,
    restriction: {
        latLngBounds: {
            north: MAP_BOUNDS_NORTH,
            south: MAP_BOUNDS_SOUTH,
            east: MAP_BOUNDS_EAST,
            west: MAP_BOUNDS_WEST,
        },
        strictBounds: true,
    },
};

function GoogleStopMap({
    stops,
    selectedStops,
    onStopSelect,
    onCreateStop,
    selectLabel = 'Add to Route',
    onlySelectedStops = false,
    className = '',
}: MapStopPickerProps) {
    const { isLoaded, loadError } = useJsApiLoader({
        id: 'vems-google-map-script',
        googleMapsApiKey: GOOGLE_MAPS_API_KEY,
        libraries: GOOGLE_MAP_LIBRARIES,
    });

    const draft = useNewStopDraft(onCreateStop);
    const { isCreatingStop, preview, moveTo } = draft;
    const [userLocation, setUserLocation] = useState<{ lat: number; lng: number } | null>(null);
    const [activeInfoStopId, setActiveInfoStopId] = useState<number | null>(null);
    // A stop opened from the search stays on the map while its info window is open
    const visibleStops = stopsOnMap(stops, selectedStops, onlySelectedStops, activeInfoStopId);

    const mapRef = useRef<google.maps.Map | null>(null);

    const handleMapLoad = useCallback((map: google.maps.Map) => {
        mapRef.current = map;
    }, []);

    const getCurrentLocation = useCallback(() => {
        if (navigator.geolocation) {
            navigator.geolocation.getCurrentPosition(
                (position) => {
                    const { latitude, longitude } = position.coords;
                    setUserLocation({ lat: latitude, lng: longitude });
                    mapRef.current?.panTo({ lat: latitude, lng: longitude });
                    mapRef.current?.setZoom(13);
                },
                (error) => {
                    console.error('Error getting location:', error);
                },
            );
        }
    }, []);

    // Google's Places Web Service (REST) blocks browser-origin requests, so
    // free-text search must go through the client-side Places library
    // instead of a fetch() call (unlike the Nominatim path). Uses the New
    // Places API (AutocompleteSuggestion/Place) rather than the deprecated
    // AutocompleteService/PlacesService — Google stopped allowing new Cloud
    // projects to enable the legacy Places API as of March 2025.
    const searchGeocoding = useCallback(
        async (query: string): Promise<GeocodingResult[]> => {
            if (!isLoaded || !google.maps.places?.AutocompleteSuggestion) {
                return [];
            }

            try {
                const { suggestions } = await google.maps.places.AutocompleteSuggestion.fetchAutocompleteSuggestions({
                    input: query,
                    includedRegionCodes: MAP_COUNTRY_CODE ? [MAP_COUNTRY_CODE] : undefined,
                });

                return suggestions
                    .filter((suggestion) => suggestion.placePrediction)
                    .map((suggestion) => ({
                        display_name: suggestion.placePrediction!.text.text,
                        place_id: suggestion.placePrediction!.placeId,
                    }));
            } catch (error) {
                console.error('Places Autocomplete request failed:', error);
                return [];
            }
        },
        [isLoaded],
    );

    // Autocomplete predictions only carry a place_id — resolve the actual
    // lat/lng via Place.fetchFields() once the user picks one.
    const handleSelectGeocodingResult = useCallback(
        async (result: GeocodingResult) => {
            if (!isLoaded || !google.maps.places?.Place) {
                return;
            }

            try {
                const place = new google.maps.places.Place({ id: result.place_id });
                await place.fetchFields({ fields: ['location', 'formattedAddress', 'displayName'] });

                if (!place.location) {
                    console.error('Could not resolve location for the selected place');
                    return;
                }

                const lat = place.location.lat();
                const lng = place.location.lng();
                mapRef.current?.panTo({ lat, lng });
                mapRef.current?.setZoom(15);

                // Show it for the user to check; it's added only when they confirm
                setActiveInfoStopId(null);
                preview({ lat, lng }, (place.displayName || result.display_name).split(',')[0].trim(), place.formattedAddress || result.display_name);
            } catch (error) {
                console.error('Place Details request failed:', error);
            }
        },
        [isLoaded, preview],
    );

    const handleMapClick = useCallback(
        (e: google.maps.MapMouseEvent) => {
            if (e.latLng) {
                moveTo({ lat: e.latLng.lat(), lng: e.latLng.lng() });
            }
        },
        [moveTo],
    );

    // Centre a saved stop and open its info window; its select button (selectLabel) picks it
    const handleSelectStop = (stop: Stop) => {
        if (stop.latitude === null || stop.longitude === null) {
            onStopSelect(stop); // nowhere to show it on the map
            return;
        }

        draft.reset();
        mapRef.current?.panTo({ lat: stop.latitude, lng: stop.longitude });
        mapRef.current?.setZoom(15);
        setActiveInfoStopId(stop.id);
    };

    const getMapCenter = (): google.maps.LatLngLiteral => {
        const [lat, lng] = centreOf(visibleStops);
        return { lat, lng };
    };

    return (
        <div className={`space-y-4 ${className}`}>
            <MapControls isCreatingStop={isCreatingStop} onToggleCreate={draft.toggle} onLocate={getCurrentLocation} />

            <LocationSearch
                stops={stops}
                selectedStops={selectedStops}
                searchGeocoding={searchGeocoding}
                onSelectStop={handleSelectStop}
                onSelectGeocodingResult={handleSelectGeocodingResult}
            />

            {isCreatingStop && <CreateStopForm draft={draft} />}

            <div className="h-96 overflow-hidden rounded-lg border">
                {loadError && (
                    <div className="flex h-full w-full items-center justify-center p-4 text-center text-sm text-destructive">
                        Failed to load Google Maps. Check VITE_GOOGLE_MAPS_API_KEY and that billing is enabled on the Google Cloud project.
                    </div>
                )}

                {!loadError && !isLoaded && (
                    <div className="flex h-full w-full items-center justify-center">
                        <div className="h-8 w-8 animate-spin rounded-full border-b-2 border-primary"></div>
                    </div>
                )}

                {!loadError && isLoaded && (
                    <GoogleMap
                        mapContainerClassName="h-full w-full"
                        center={getMapCenter()}
                        zoom={MAP_DEFAULT_ZOOM}
                        options={googleMapOptions}
                        onClick={handleMapClick}
                        onLoad={handleMapLoad}
                    >
                        {visibleStops.map((stop) => (
                            <GMarker
                                key={stop.id}
                                position={{ lat: stop.latitude!, lng: stop.longitude! }}
                                onClick={() => setActiveInfoStopId(stop.id)}
                            >
                                {activeInfoStopId === stop.id && (
                                    <InfoWindow onCloseClick={() => setActiveInfoStopId(null)}>
                                        <div className="p-2">
                                            <h3 className="font-semibold">{stop.name}</h3>
                                            <p className="text-sm text-gray-600">{stop.address}</p>
                                            {isStopSelectedIn(selectedStops, stop.id) && (
                                                <Badge variant="secondary" className="mt-2">
                                                    Order: {getStopOrderIn(selectedStops, stop.id)}
                                                </Badge>
                                            )}
                                            {!isStopSelectedIn(selectedStops, stop.id) && (
                                                <Button type="button" size="sm" className="mt-2 w-full" onClick={() => onStopSelect(stop)}>
                                                    {selectLabel}
                                                </Button>
                                            )}
                                        </div>
                                    </InfoWindow>
                                )}
                            </GMarker>
                        ))}

                        {draft.position && (
                            <GMarker
                                position={{ lat: draft.position.lat, lng: draft.position.lng }}
                                icon={{
                                    url: NEW_STOP_ICON_URL,
                                    scaledSize: new google.maps.Size(25, 41),
                                }}
                            />
                        )}

                        {userLocation && (
                            <GMarker
                                position={{ lat: userLocation.lat, lng: userLocation.lng }}
                                icon={{
                                    url: USER_LOCATION_ICON_URL,
                                    scaledSize: new google.maps.Size(20, 20),
                                }}
                            />
                        )}
                    </GoogleMap>
                )}
            </div>
        </div>
    );
}

export default function MapStopPicker(props: MapStopPickerProps) {
    return USE_GOOGLE_MAPS ? <GoogleStopMap {...props} /> : <LeafletStopMap {...props} />;
}

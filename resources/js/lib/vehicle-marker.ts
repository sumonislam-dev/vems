import L from 'leaflet';

/** Marker colours: live green, stale amber, and a blue ring for the selected vehicle */
export const LIVE_COLOUR = '#16a34a';
export const STALE_COLOUR = '#f59e0b';
export const SELECTED_RING = '#2563eb';

/**
 * A car-shaped marker (the lucide "car" outline) on a coloured disc. Its colour
 * shows whether the position is recent; the blue ring marks the selected vehicle.
 */
export function vehicleIcon(isStale: boolean, isSelected: boolean): L.DivIcon {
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

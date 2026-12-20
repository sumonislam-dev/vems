type NamedZone = { name: string };

/**
 * A user's zones as one label: "All Zones" for view-all-zones, else their
 * access zones (several, comma-separated), else their primary zone.
 */
export function userZonesLabel(accessZones: NamedZone[] | null | undefined, zone: NamedZone | null | undefined, hasAllZones = false): string {
    if (hasAllZones) {
        return 'All Zones';
    }

    if (accessZones?.length) {
        return accessZones.map((z) => z.name).join(', ');
    }

    return zone?.name || 'No Zone';
}

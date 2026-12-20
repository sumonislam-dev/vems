import { LucideIcon } from 'lucide-react';
import type { Config } from 'ziggy-js';
import type { User } from './user';

export interface AvailableZone {
    id: number;
    name: string;
}

export interface Auth {
    user: User;
    permissions?: string[];
    roles?: string[];
    availableZones?: AvailableZone[];
    activeZoneId?: number | null;
    canGrantAllZones?: boolean;
}

export interface NotificationItem {
    id: string;
    message: string;
    url: string | null;
    read: boolean;
    time: string;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    href: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
    children?: NavItem[];
    /** Permission name(s) required to show this item. An array means "any of". Omit to always show. */
    permission?: string | string[];
}

export interface SharedData {
    name: string;
    quote: { message: string; author: string };
    auth: Auth;
    /** null for users without view-notifications */
    notifications: { unread_count: number; items: NotificationItem[] } | null;
    ziggy: Config & { location: string };
    sidebarOpen: boolean;
    flash: {
        success?: string;
        error?: string;
        warning?: string;
        info?: string;
        import_report?: ImportReport | null;
    };
    [key: string]: unknown;
}

/** One row of an uploaded import file and what happened to it */
export interface ImportReportRow {
    /** Row number in the spreadsheet (the header is row 1) */
    row: number;
    status: 'imported' | 'skipped';
    trip_id: number | null;
    trip_number: string | null;
    errors: { column: string; message: string }[];
    notes: string[];
    /** The import columns as read from the file */
    values: Record<string, string | null>;
}

/** Row-by-row result of a file import (TripsImport::report()) */
export interface ImportReport {
    title: string;
    file_name: string;
    /** Set when an unexpected error ended the import early */
    stopped: string | null;
    columns: string[];
    total_rows: number;
    imported_count: number;
    skipped_count: number;
    rows: ImportReportRow[];
}

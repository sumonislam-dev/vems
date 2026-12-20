import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle } from '@/components/ui/dialog';
import { cn } from '@/lib/utils';
import { ImportReport, ImportReportRow, SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { AlertTriangle, CheckCircle2, Download, FileSpreadsheet, XCircle } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

type Filter = 'all' | 'imported' | 'skipped';

/** The file columns shown in the table; every column is in the CSV downloads */
const SHOWN_COLUMNS: { key: string; label: string }[] = [
    { key: 'scheduled_date', label: 'Date' },
    { key: 'start_time', label: 'Start' },
    { key: 'end_time', label: 'End' },
    { key: 'trip_type', label: 'Type' },
    { key: 'priority', label: 'Priority' },
    { key: 'department_code', label: 'Dept' },
    { key: 'passenger_count', label: 'Passengers' },
    { key: 'vehicle_registration', label: 'Vehicle' },
];

function csvCell(value: string | number | null | undefined): string {
    const text = value === null || value === undefined ? '' : String(value);

    return /[",\n\r]/.test(text) ? `"${text.replace(/"/g, '""')}"` : text;
}

function downloadCsv(fileName: string, header: string[], rows: (string | number | null)[][]) {
    const csv = [header, ...rows].map((row) => row.map(csvCell).join(',')).join('\r\n');
    // The BOM makes Excel open the file as UTF-8
    const url = URL.createObjectURL(new Blob(['﻿' + csv], { type: 'text/csv;charset=utf-8' }));
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    link.click();
    URL.revokeObjectURL(url);
}

function problems(row: ImportReportRow): string {
    return row.errors.map((error) => `${error.column}: ${error.message}`).join(' | ');
}

/**
 * The row-by-row result of a file import, opened after the upload from the
 * import_report flash (see TripsImport::report()): totals at a glance, which
 * rows became which trip, which rows were skipped and why, and CSV
 * downloads of the whole report or of the skipped rows to fix and re-upload.
 */
export function ImportReportDialog() {
    const report = usePage<SharedData>().props.flash?.import_report ?? null;
    const [shown, setShown] = useState<ImportReport | null>(null);
    const [filter, setFilter] = useState<Filter>('all');

    // A new upload brings a new report; keep it open across later page reloads
    useEffect(() => {
        if (report) {
            setShown(report);
            setFilter(report.skipped_count > 0 ? 'skipped' : 'all');
        }
    }, [report]);

    const rows = useMemo(() => (shown?.rows ?? []).filter((row) => filter === 'all' || row.status === filter), [shown, filter]);

    if (!shown) {
        return null;
    }

    const baseName = shown.file_name.replace(/\.[^.]+$/, '') || 'import';

    const downloadReport = () =>
        downloadCsv(
            `${baseName}_import_report.csv`,
            ['row', 'status', 'trip_number', 'problems', 'notes', ...shown.columns],
            shown.rows.map((row) => [
                row.row,
                row.status,
                row.trip_number,
                problems(row),
                row.notes.join(' | '),
                ...shown.columns.map((column) => row.values[column]),
            ]),
        );

    // Same columns as the template plus "errors": fix the values, then upload
    // this file again (the import ignores the errors column)
    const downloadSkipped = () =>
        downloadCsv(
            `${baseName}_skipped_rows.csv`,
            [...shown.columns, 'errors'],
            shown.rows
                .filter((row) => row.status === 'skipped')
                .map((row) => [...shown.columns.map((column) => row.values[column]), `row ${row.row}: ${problems(row)}`]),
        );

    const filters: { value: Filter; label: string; count: number }[] = [
        { value: 'all', label: 'All rows', count: shown.total_rows },
        { value: 'imported', label: 'Imported', count: shown.imported_count },
        { value: 'skipped', label: 'Skipped', count: shown.skipped_count },
    ];

    return (
        <Dialog open onOpenChange={(open) => !open && setShown(null)}>
            <DialogContent className="flex max-h-[90vh] flex-col sm:max-w-6xl">
                <DialogHeader>
                    <DialogTitle className="flex items-center gap-2">
                        <FileSpreadsheet className="h-5 w-5" />
                        {shown.title}
                    </DialogTitle>
                    <DialogDescription>
                        File: <span className="font-medium text-foreground">{shown.file_name}</span>. Row numbers are the spreadsheet's (row 1 is the
                        header).
                    </DialogDescription>
                </DialogHeader>

                {shown.stopped && (
                    <div className="flex items-start gap-2 rounded-md border border-destructive/40 bg-destructive/10 p-3 text-sm text-destructive">
                        <XCircle className="mt-0.5 h-4 w-4 shrink-0" />
                        {shown.stopped}
                    </div>
                )}

                <div className="grid grid-cols-3 gap-3">
                    <div className="rounded-lg border p-3">
                        <p className="text-sm text-muted-foreground">Rows read</p>
                        <p className="text-2xl font-bold">{shown.total_rows}</p>
                    </div>
                    <div className="rounded-lg border border-green-200 bg-green-50 p-3 dark:border-green-900 dark:bg-green-950/40">
                        <p className="flex items-center gap-1 text-sm text-green-700 dark:text-green-400">
                            <CheckCircle2 className="h-4 w-4" /> Imported
                        </p>
                        <p className="text-2xl font-bold text-green-700 dark:text-green-400">{shown.imported_count}</p>
                    </div>
                    <div
                        className={cn(
                            'rounded-lg border p-3',
                            shown.skipped_count > 0 && 'border-red-200 bg-red-50 dark:border-red-900 dark:bg-red-950/40',
                        )}
                    >
                        <p
                            className={cn(
                                'flex items-center gap-1 text-sm',
                                shown.skipped_count > 0 ? 'text-red-700 dark:text-red-400' : 'text-muted-foreground',
                            )}
                        >
                            <XCircle className="h-4 w-4" /> Skipped (not imported)
                        </p>
                        <p className={cn('text-2xl font-bold', shown.skipped_count > 0 && 'text-red-700 dark:text-red-400')}>{shown.skipped_count}</p>
                    </div>
                </div>

                {shown.total_rows === 0 ? (
                    <p className="py-6 text-center text-sm text-muted-foreground">
                        No rows with data were found. Fill in the "Trips" sheet of the template, one row per trip.
                    </p>
                ) : (
                    <>
                        <div className="flex flex-wrap gap-2">
                            {filters.map((option) => (
                                <Button
                                    key={option.value}
                                    type="button"
                                    size="sm"
                                    variant={filter === option.value ? 'default' : 'outline'}
                                    onClick={() => setFilter(option.value)}
                                >
                                    {option.label} ({option.count})
                                </Button>
                            ))}
                        </div>

                        <div className="min-h-0 flex-1 overflow-auto rounded-md border">
                            <table className="w-full text-sm">
                                <thead className="sticky top-0 bg-muted">
                                    <tr className="text-left">
                                        <th className="px-3 py-2 font-medium">Row</th>
                                        <th className="px-3 py-2 font-medium">Result</th>
                                        <th className="px-3 py-2 font-medium">Trip</th>
                                        {SHOWN_COLUMNS.map((column) => (
                                            <th key={column.key} className="px-3 py-2 font-medium whitespace-nowrap">
                                                {column.label}
                                            </th>
                                        ))}
                                        <th className="px-3 py-2 font-medium">Problems / notes</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {rows.map((row) => {
                                        const failing = new Set(row.errors.map((error) => error.column));

                                        return (
                                            <tr
                                                key={row.row}
                                                className={cn('border-t align-top', row.status === 'skipped' && 'bg-red-50/60 dark:bg-red-950/20')}
                                            >
                                                <td className="px-3 py-2 font-mono">{row.row}</td>
                                                <td className="px-3 py-2">
                                                    {row.status === 'imported' ? (
                                                        <Badge className="bg-green-600 text-white">Imported</Badge>
                                                    ) : (
                                                        <Badge variant="destructive">Skipped</Badge>
                                                    )}
                                                </td>
                                                <td className="px-3 py-2 whitespace-nowrap">
                                                    {row.trip_id ? (
                                                        <Link
                                                            href={route('trips.show', row.trip_id)}
                                                            className="font-medium text-primary hover:underline"
                                                        >
                                                            {row.trip_number}
                                                        </Link>
                                                    ) : (
                                                        <span className="text-muted-foreground">—</span>
                                                    )}
                                                </td>
                                                {SHOWN_COLUMNS.map((column) => (
                                                    <td
                                                        key={column.key}
                                                        className={cn(
                                                            'px-3 py-2 whitespace-nowrap',
                                                            failing.has(column.key) && 'font-semibold text-red-700 dark:text-red-400',
                                                        )}
                                                    >
                                                        {row.values[column.key] ?? (failing.has(column.key) ? '(blank)' : '')}
                                                    </td>
                                                ))}
                                                <td className="min-w-72 px-3 py-2">
                                                    {row.errors.map((error, index) => (
                                                        <p key={index} className="text-red-700 dark:text-red-400">
                                                            <span className="font-mono font-semibold">{error.column}</span>: {error.message}
                                                        </p>
                                                    ))}
                                                    {row.notes.map((note, index) => (
                                                        <p key={index} className="flex items-start gap-1 text-amber-700 dark:text-amber-400">
                                                            <AlertTriangle className="mt-0.5 h-3.5 w-3.5 shrink-0" />
                                                            {note}
                                                        </p>
                                                    ))}
                                                    {row.status === 'imported' && row.errors.length === 0 && row.notes.length === 0 && (
                                                        <span className="text-muted-foreground">Pending approval</span>
                                                    )}
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>
                    </>
                )}

                <DialogFooter className="gap-2 sm:justify-between">
                    <div className="flex flex-wrap gap-2">
                        <Button type="button" variant="outline" onClick={downloadReport} disabled={shown.total_rows === 0}>
                            <Download className="mr-2 h-4 w-4" />
                            Download full report (CSV)
                        </Button>
                        {shown.skipped_count > 0 && (
                            <Button type="button" variant="outline" onClick={downloadSkipped}>
                                <Download className="mr-2 h-4 w-4" />
                                Download skipped rows to fix (CSV)
                            </Button>
                        )}
                    </div>
                    <Button type="button" onClick={() => setShown(null)}>
                        Close
                    </Button>
                </DialogFooter>
            </DialogContent>
        </Dialog>
    );
}

<?php

namespace App\Http\Controllers;

use App\Exports\TripsImportTemplate;
use App\Imports\TripsImport;
use App\Services\TripCreator;
use App\Services\TripNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Support\Facades\Log;
use Maatwebsite\Excel\Facades\Excel;
use Throwable;

/**
 * Bulk trip requests from Excel: the template download and the upload
 * (see TripsImport for the columns and rules).
 */
class TripImportController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:import-trips'),
        ];
    }

    public function template(Request $request)
    {
        return Excel::download(new TripsImportTemplate($request->user()), 'trips_import_template.xlsx');
    }

    public function store(Request $request, TripCreator $creator, TripNotifier $notifier): RedirectResponse
    {
        $request->validate([
            'file' => ['required', 'file', 'mimes:csv,txt,xlsx,xls', 'max:5120'],
        ]);

        // A big file can take longer than the default 30 s PHP limit
        set_time_limit(300);

        $import = new TripsImport($request->user(), $creator);
        $fileName = $request->file('file')->getClientOriginalName();

        try {
            Excel::import($import, $request->file('file'));
        } catch (Throwable $e) {
            // Rows before the failure are saved (each row commits on its own)
            Log::error('Trip import stopped.', ['error' => $e->getMessage(), 'imported' => $import->trips->count(), 'user_id' => $request->user()->id]);
            $notifier->imported($import->trips);

            return back()
                ->with('error', "Import stopped by an unexpected error after {$import->trips->count()} trip(s) were imported. Check the trip list before importing the file again.")
                ->with('import_report', $import->report($fileName, 'An unexpected error stopped the import. Rows not listed here were not imported.'));
        }

        $notifier->imported($import->trips);

        // The full row-by-row report opens on the page (see ImportReportDialog)
        $report = $import->report($fileName);
        $back = back()->with('import_report', $report);

        if ($report['total_rows'] === 0) {
            return $back->with('warning', 'No trips found in the file. Fill in the "Trips" sheet of the template, one row per trip.');
        }

        if ($report['skipped_count'] > 0) {
            return $back->with('warning', "Imported {$report['imported_count']} of {$report['total_rows']} row(s); {$report['skipped_count']} row(s) skipped. See the import report for the reasons.");
        }

        return $back->with('success', "Imported all {$report['imported_count']} row(s). The trips are pending approval.");
    }
}

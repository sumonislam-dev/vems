<?php

namespace App\Http\Controllers;

use App\Exceptions\AttendanceActionException;
use App\Exports\AttendanceReportExport;
use App\Models\AttendanceEvent;
use App\Models\AttendanceRecord;
use App\Models\Factory;
use App\Models\User;
use App\Services\AttendanceService;
use App\Services\TodayTripRows;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AttendanceController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:capture-own-attendance', only: ['index', 'checkIn', 'checkOut', 'breakStart', 'breakEnd']),
            new Middleware('permission:manage-attendance', only: ['correctEvent']),
            new Middleware('permission:view-attendance-reports', only: ['reports']),
            new Middleware('permission:export-attendance-reports', only: ['exportReports']),
        ];
    }

    public function __construct(private AttendanceService $attendance) {}

    /**
     * §11.2: the authenticated user's own today status + event trail.
     */
    public function index(Request $request)
    {
        $user = $request->user();
        $record = $this->attendance->todaysRecord($user);
        $record?->load(['events' => fn ($q) => $q->orderBy('event_time')]);

        return Inertia::render('attendance/index', [
            'attendanceMode' => $user->attendanceMode(),
            'today' => $record ? $this->presentRecord($record) : null,
            'trips' => TodayTripRows::for($user),
            'history' => $this->attendance->history($user)->map(fn (AttendanceRecord $r) => $this->presentRecord($r)),
            'factories' => Factory::select('id', 'name')->orderBy('name')->get(),
        ]);
    }

    /**
     * The day is no longer opened from the office. It opens when the employee
     * checks in on a counted trip (training, inspection, complaints, incident
     * inspection) — see TripDayAttendance and PassengerAttendanceService::checkIn().
     */
    public function checkIn(Request $request)
    {
        return back()->with('error', 'Attendance counts from your trip. Check in on a started training, inspection, complaints or incident inspection trip.');
    }

    /**
     * Close the day. The rules (including checking the user out of trips
     * still running) live in AttendanceService::checkOut().
     */
    public function checkOut(Request $request)
    {
        return $this->attempt(
            fn () => $this->attendance->checkOut($request->user(), $request->all(), $this->context($request)),
            'Checked out successfully.',
        );
    }

    public function breakStart(Request $request)
    {
        return $this->attempt(
            fn () => $this->attendance->startBreak($request->user(), $request->all(), $this->context($request)),
            'Break started.',
        );
    }

    public function breakEnd(Request $request)
    {
        return $this->attempt(
            fn () => $this->attendance->endBreak($request->user(), $request->all(), $this->context($request)),
            'Break ended.',
        );
    }

    /**
     * §10/§11.2: admin/manager cross-employee report.
     */
    public function reports(Request $request)
    {
        $query = $this->reportsQuery($request);

        $sortColumn = in_array($request->get('sort'), ['work_date', 'check_in_at', 'check_out_at', 'net_minutes'])
            ? $request->get('sort')
            : 'work_date';
        $sortDirection = $request->get('direction', 'desc') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortColumn, $sortDirection);

        $records = $query->paginate($request->get('per_page', 20))->withQueryString();
        AttendanceReportExport::attachTripDrivers($records->getCollection())
            ->each(fn (AttendanceRecord $record) => $record->setAttribute('source', $record->checkInSource()));

        $stats = [
            'total' => AttendanceRecord::count(),
            'checked_in_today' => AttendanceRecord::whereDate('work_date', today()->toDateString())->whereIn('status', ['checked_in', 'on_break'])->count(),
            'anomalies' => AttendanceRecord::where('has_anomaly', true)->count(),
            'used_transport' => AttendanceRecord::where('used_transport', true)->count(),
        ];

        return Inertia::render('attendance/reports', [
            'records' => $records,
            'stats' => $stats,
            'users' => User::active()->orderBy('name')->get(['id', 'name', 'employee_id']),
            'queryParams' => $request->only(['date_from', 'date_to', 'department_id', 'user_id', 'source', 'used_transport', 'has_anomaly', 'sort', 'direction', 'per_page']),
        ]);
    }

    /**
     * Same filters as reports(), shared with exportReports() so the
     * downloaded file always matches what's on screen.
     */
    protected function reportsQuery(Request $request)
    {
        $query = AttendanceRecord::with([
            'user:id,name,employee_id,department_id',
            'user.department:id,name',
            // The trip's driver is filled in by AttendanceReportExport::attachTripDrivers()
            'tripPassengerEvent.trip:id,trip_number,trip_type,driver_id,vehicle_id,scheduled_date',
            'events' => fn ($q) => $q->where('is_valid', true)->orderBy('event_time')->with('factory:id,name,address'),
        ]);

        if ($request->filled('date_from')) {
            $query->whereDate('work_date', '>=', $request->date_from);
        }

        if ($request->filled('date_to')) {
            $query->whereDate('work_date', '<=', $request->date_to);
        }

        if ($request->filled('department_id')) {
            $query->whereHas('user', fn ($q) => $q->where('department_id', $request->department_id));
        }

        if ($request->filled('user_id')) {
            $query->where('user_id', $request->user_id);
        }

        // The events carry the source (see AttendanceRecord::checkInSource())
        if ($request->filled('source')) {
            $query->whereHas('events', fn ($q) => $q->where('event_type', 'check_in')->where('is_valid', true)->where('source', $request->source));
        }

        if ($request->filled('used_transport')) {
            $query->where('used_transport', $request->used_transport === 'yes');
        }

        if ($request->filled('has_anomaly')) {
            $query->where('has_anomaly', $request->has_anomaly === 'yes');
        }

        return $query;
    }

    public function exportReports(Request $request)
    {
        $query = $this->reportsQuery($request)->orderBy('work_date');
        $format = in_array($request->get('format'), ['csv', 'excel', 'pdf']) ? $request->get('format') : 'csv';
        $timestamp = now()->format('Ymd_His');

        return match ($format) {
            'excel' => Excel::download(new AttendanceReportExport(clone $query), "attendance-report-{$timestamp}.xlsx"),
            'pdf' => $this->exportPdf(clone $query, $timestamp),
            default => $this->exportCsv(clone $query, $timestamp),
        };
    }

    private function exportCsv($query, string $timestamp): StreamedResponse
    {
        $fileName = "attendance-report-{$timestamp}.csv";

        return response()->streamDownload(function () use ($query) {
            $handle = fopen('php://output', 'w');

            fputcsv($handle, AttendanceReportExport::headingList());

            $query->chunk(200, function ($records) use ($handle) {
                foreach (AttendanceReportExport::attachTripDrivers($records) as $record) {
                    fputcsv($handle, AttendanceReportExport::mapRow($record));
                }
            });

            fclose($handle);
        }, $fileName, [
            'Content-Type' => 'text/csv',
        ]);
    }

    private function exportPdf($query, string $timestamp)
    {
        $records = AttendanceReportExport::attachTripDrivers($query->get());

        $pdf = Pdf::loadView('exports.attendance-report-pdf', [
            'headings' => AttendanceReportExport::headingList(),
            'rows' => $records->map(fn (AttendanceRecord $record) => AttendanceReportExport::mapRow($record)),
            'exportDate' => now()->format('F j, Y g:i A'),
            'totalRecords' => $records->count(),
        ]);

        $pdf->setPaper('A4', 'landscape')
            ->setOptions([
                'defaultFont' => 'Arial',
                'isRemoteEnabled' => true,
                'isHtml5ParserEnabled' => true,
                'chroot' => public_path(),
            ]);

        return $pdf->download("attendance-report-{$timestamp}.pdf");
    }

    public function correctEvent(Request $request, AttendanceEvent $event)
    {
        $validated = $request->validate([
            'event_type' => 'required|in:check_in,check_out,break_start,break_end,correction',
            'event_time' => 'required|date',
            'void_reason' => 'required|string|max:1000',
        ]);

        $record = $event->attendanceRecord;

        $record->correctEvent($event, array_merge($validated, [
            'actor_user_id' => $request->user()?->id,
            'source' => 'manual',
        ]));

        return back()->with('success', 'Attendance event corrected successfully.');
    }

    /** Where the request came from, for the attendance event */
    private function context(Request $request): array
    {
        return ['ip_address' => $request->ip()];
    }

    /** Run an attendance action and flash its result; a refused action flashes the reason */
    private function attempt(callable $action, string $success)
    {
        try {
            $action();
        } catch (AttendanceActionException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $success);
    }

    protected function presentRecord(AttendanceRecord $record): array
    {
        return [
            'id' => $record->id,
            'work_date' => $record->work_date->toDateString(),
            'status' => $record->status,
            'check_in_at' => $record->check_in_at?->toIso8601String(),
            'check_out_at' => $record->check_out_at?->toIso8601String(),
            'break_minutes' => $record->break_minutes,
            'gross_minutes' => $record->gross_minutes,
            'net_minutes' => $record->net_minutes,
            'overtime_minutes' => $record->overtime_minutes,
            'source' => $record->source,
            'used_transport' => $record->used_transport,
            'has_anomaly' => $record->has_anomaly,
            'trip' => $record->tripPassengerEvent?->trip
                ? ['id' => $record->tripPassengerEvent->trip->id, 'trip_number' => $record->tripPassengerEvent->trip->trip_number]
                : null,
            'events' => $record->relationLoaded('events')
                ? $record->events->map(fn (AttendanceEvent $e) => [
                    'id' => $e->id,
                    'event_type' => $e->event_type,
                    'event_time' => $e->event_time->toIso8601String(),
                    'latitude' => $e->latitude,
                    'longitude' => $e->longitude,
                    'factory_id' => $e->factory_id,
                    'location_name' => $e->location_name,
                    'is_valid' => $e->is_valid,
                    'void_reason' => $e->void_reason,
                ])
                : [],
        ];
    }
}

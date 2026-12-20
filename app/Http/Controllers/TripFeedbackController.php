<?php

namespace App\Http\Controllers;

use App\Models\TripFeedback;
use App\Services\ComplaintService;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Inertia\Inertia;

class TripFeedbackController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return [
            new Middleware('permission:view-complaints|view-own-complaints', only: ['index', 'show']),
            new Middleware('permission:create-complaints', only: ['create', 'store']),
            new Middleware('permission:delete-complaints', only: ['destroy']),
        ];
    }

    /** Kept for the reports and dashboard that read it here; the list lives on TripFeedback */
    public const CATEGORIES = TripFeedback::CATEGORIES;

    public function __construct(private ComplaintService $complaints) {}

    /**
     * Display a listing of feedback/complaints, scoped to what the user is allowed to see.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'sort' => 'nullable|in:created_at,subject,status,priority,type',
            'direction' => 'nullable|in:asc,desc',
            'filters' => 'nullable|array',
            'filters.type' => 'nullable|array',
            'filters.type.*' => 'in:feedback,complaint',
            'filters.category' => 'nullable|array',
            'filters.category.*' => 'in:'.implode(',', array_keys(self::CATEGORIES)),
            'filters.status' => 'nullable|array',
            'filters.status.*' => 'in:open,in_review,resolved,closed',
            'filters.priority' => 'nullable|array',
            'filters.priority.*' => 'in:low,medium,high,critical',
        ]);

        $query = TripFeedback::with(['trip:id,trip_number,scheduled_date', 'submitter:id,name', 'assignee:id,name'])
            ->visibleTo($user);

        // The data table sends filters[<column>][]=<value> (multi-select)
        foreach (['type', 'category', 'status', 'priority'] as $column) {
            if (! empty($validated['filters'][$column])) {
                $query->whereIn($column, $validated['filters'][$column]);
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('subject', 'like', "%{$search}%")
                    ->orWhereHas('trip', fn ($tq) => $tq->where('trip_number', 'like', "%{$search}%"));
            });
        }

        $sortColumn = $request->get('sort', 'created_at');
        $sortDirection = $request->get('direction', 'desc') === 'asc' ? 'asc' : 'desc';
        $query->orderBy($sortColumn, $sortDirection);

        $items = $query->paginate($request->get('per_page', 15))->withQueryString();
        $items->getCollection()->each->hideAnonymousSubmitterFrom($user);

        $scopedStats = TripFeedback::visibleTo($user)->selectRaw(
            'COUNT(*) as total, '.
            "SUM(CASE WHEN status = 'open' THEN 1 ELSE 0 END) as open, ".
            "SUM(CASE WHEN status = 'in_review' THEN 1 ELSE 0 END) as in_review, ".
            "SUM(CASE WHEN status = 'resolved' THEN 1 ELSE 0 END) as resolved, ".
            "SUM(CASE WHEN status = 'closed' THEN 1 ELSE 0 END) as closed"
        )->first();

        return Inertia::render('complaints/index', [
            'items' => $items,
            'stats' => [
                'total' => (int) ($scopedStats->total ?? 0),
                'open' => (int) ($scopedStats->open ?? 0),
                'in_review' => (int) ($scopedStats->in_review ?? 0),
                'resolved' => (int) ($scopedStats->resolved ?? 0),
                'closed' => (int) ($scopedStats->closed ?? 0),
            ],
            'categories' => self::CATEGORIES,
            'canViewAll' => $user->can('view-complaints'),
            'queryParams' => $request->only(['search', 'filters', 'sort', 'direction', 'per_page']),
        ]);
    }

    /**
     * Show the form for submitting feedback/a complaint about a trip.
     */
    public function create(Request $request)
    {
        $user = $request->user();

        $trips = $this->complaints->tripsFor($user)
            ->select(['id', 'trip_number', 'scheduled_date', 'description'])
            ->orderByDesc('scheduled_date')
            ->limit(100)
            ->get();

        return Inertia::render('complaints/create', [
            'trips' => $trips,
            'defaultTripId' => $request->integer('trip_id') ?: null,
            'categories' => self::CATEGORIES,
        ]);
    }

    /**
     * Store a newly submitted feedback/complaint.
     */
    public function store(Request $request)
    {
        $feedback = $this->complaints->submit($request->user(), $request->all());

        return redirect()->route('complaints.show', $feedback)
            ->with('success', $feedback->type === 'complaint' ? 'Complaint submitted successfully.' : 'Feedback submitted successfully.');
    }

    /**
     * Display the specified feedback/complaint.
     */
    public function show(Request $request, TripFeedback $complaint)
    {
        abort_unless($this->complaints->mayView($request->user(), $complaint), 403);

        $complaint->load([
            'trip:id,trip_number,scheduled_date,description',
            'submitter:id,name',
            'assignee:id,name',
            'resolver:id,name',
        ]);

        return Inertia::render('complaints/show', [
            'item' => $complaint->hideAnonymousSubmitterFrom($request->user()),
            'categories' => self::CATEGORIES,
        ]);
    }

    /**
     * Remove the specified feedback/complaint (spam/duplicate cleanup).
     */
    public function destroy(TripFeedback $complaint)
    {
        $complaint->delete();

        return redirect()->route('complaints.index')->with('success', 'Entry deleted.');
    }
}

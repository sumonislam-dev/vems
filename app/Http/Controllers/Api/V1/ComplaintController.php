<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\ComplaintResource;
use App\Models\TripFeedback;
use App\Services\ComplaintService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Complaints and feedback from the mobile app: the form choices, filing one,
 * and following its status. The rules (which trips, who sees what) are in
 * ComplaintService, shared with the web. Handling complaints stays on the
 * web.
 */
class ComplaintController extends Controller
{
    /** How far back the form offers trips to complain about */
    public const TRIP_CHOICE_DAYS = 60;

    public function __construct(private ComplaintService $complaints) {}

    /**
     * Types, categories, and the user's trips from the last 60 days up to
     * today that they may file about (newest first, at most 100).
     */
    public function options(Request $request): JsonResponse
    {
        $trips = $this->complaints->tripsFor($request->user())
            ->whereDate('scheduled_date', '>=', today()->subDays(self::TRIP_CHOICE_DAYS)->toDateString())
            ->whereDate('scheduled_date', '<=', today()->toDateString())
            ->orderByDesc('scheduled_date')
            ->orderByDesc('scheduled_start_time')
            ->limit(100)
            ->get(['id', 'trip_number', 'scheduled_date', 'scheduled_start_time', 'trip_type', 'status', 'start_location', 'end_location']);

        return response()->json([
            'data' => [
                'types' => self::choices(TripFeedback::TYPES),
                'categories' => self::choices(TripFeedback::CATEGORIES),
                'trips' => $trips->map(fn ($trip) => [
                    'id' => $trip->id,
                    'trip_number' => $trip->trip_number,
                    'scheduled_date' => $trip->scheduled_date?->format('Y-m-d'),
                    'scheduled_start_time' => $trip->scheduled_start_time ? substr((string) $trip->scheduled_start_time, 0, 5) : null,
                    'trip_type' => $trip->trip_type,
                    'status' => $trip->status,
                    'start_location' => $trip->start_location,
                    'end_location' => $trip->end_location,
                ]),
            ],
        ]);
    }

    /**
     * The user's own complaints, or everyone's with view-complaints
     * (?mine=1 for only their own). Newest first.
     * Also ?status[]=, ?type=, ?per_page= (max 50).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'status' => 'nullable|array',
            'status.*' => Rule::in(TripFeedback::STATUSES),
            'type' => ['nullable', Rule::in(array_keys(TripFeedback::TYPES))],
            'mine' => 'nullable|boolean',
            'per_page' => 'nullable|integer|min:1|max:50',
        ]);
        $user = $request->user();

        $complaints = TripFeedback::visibleTo($user)
            ->with($this->relations())
            ->when($validated['status'] ?? null, fn ($q, $statuses) => $q->whereIn('status', $statuses))
            ->when($validated['type'] ?? null, fn ($q, $type) => $q->where('type', $type))
            ->when($request->boolean('mine'), fn ($q) => $q->where('submitted_by', $user->id))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($validated['per_page'] ?? 15)
            ->withQueryString();

        $complaints->getCollection()->each->hideAnonymousSubmitterFrom($user);

        return ComplaintResource::collection($complaints);
    }

    /**
     * File a complaint or feedback. Priority is not taken from the app:
     * it starts low and staff set it during triage (plan §4.3A).
     */
    public function store(Request $request): JsonResponse
    {
        $complaint = $this->complaints->submit($request->user(), $request->except('priority'));

        return ComplaintResource::make($complaint->load($this->relations()))
            ->response()
            ->setStatusCode(201);
    }

    public function show(Request $request, TripFeedback $complaint): ComplaintResource
    {
        abort_unless($this->complaints->mayView($request->user(), $complaint), 403);

        return ComplaintResource::make(
            $complaint->load($this->relations())->hideAnonymousSubmitterFrom($request->user())
        );
    }

    /**
     * Being allowed to see the complaint is what grants seeing the people on
     * it, so their zone scope is skipped (see BelongsToZone).
     */
    private function relations(): array
    {
        return [
            'trip:id,trip_number,scheduled_date',
            'submitter' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
            'assignee' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
            'resolver' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
        ];
    }

    /** @return list<array{value: string, label: string}> */
    private static function choices(array $labels): array
    {
        return collect($labels)->map(fn (string $label, string $value) => compact('value', 'label'))->values()->all();
    }
}

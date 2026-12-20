<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TripStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\StoreTripRequest;
use App\Http\Resources\Api\V1\TripDetailResource;
use App\Http\Resources\Api\V1\TripResource;
use App\Models\Trip;
use App\Models\User;
use App\Services\TripCreator;
use App\Services\TripNotifier;
use App\Services\TripStateService;
use App\Services\VehicleTracking\TripVehicleLocationService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/**
 * Trips for the mobile app: list, detail, request, approvals (approve,
 * reject), start, complete, vehicle position.
 * Who sees which trip is Trip::scopeVisibleTo(), the same rule as the web;
 * the rules for changing a trip are in TripStateService.
 */
class TripController extends Controller
{
    public function __construct(
        private TripStateService $states,
        private TripVehicleLocationService $locations,
    ) {}

    /**
     * ?scope=today     today's trips (not rejected or cancelled), plus any trip still in progress
     * ?scope=upcoming  not started yet (pending, approved, assigned), from today on, soonest first
     * ?scope=history   completed, rejected or cancelled, latest first
     * (no scope)       everything, in the web list's order
     *
     * Also ?date=Y-m-d, ?status[]=..., ?per_page= (max 50).
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate([
            'scope' => ['nullable', Rule::in(['today', 'upcoming', 'history'])],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'status' => ['nullable', 'array'],
            'status.*' => [Rule::in(TripStatus::values())],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);

        $query = Trip::query()
            ->visibleTo($request->user())
            ->with($this->cardRelations())
            ->withCount('passengers');

        match ($validated['scope'] ?? null) {
            'today' => $query
                ->where(fn (Builder $q) => $q
                    ->where(fn (Builder $today) => $today
                        ->whereDate('scheduled_date', today())
                        ->whereNotIn('status', TripStatus::dropped()))
                    ->orWhere('status', TripStatus::InProgress->value))
                ->listOrder(),
            'upcoming' => $query
                ->whereIn('status', TripStatus::valuesOf(TripStatus::Pending, TripStatus::Approved, TripStatus::Assigned))
                ->whereDate('scheduled_date', '>=', today())
                ->orderBy('scheduled_date')
                ->orderBy('scheduled_start_time')
                ->orderBy('id'),
            'history' => $query
                ->whereIn('status', TripStatus::valuesOf(TripStatus::Completed, TripStatus::Rejected, TripStatus::Cancelled))
                ->orderByDesc('scheduled_date')
                ->orderByDesc('scheduled_start_time')
                ->orderByDesc('id'),
            default => $query->listOrder(),
        };

        if (! empty($validated['date'])) {
            $query->whereDate('scheduled_date', $validated['date']);
        }

        if (! empty($validated['status'])) {
            $query->whereIn('status', $validated['status']);
        }

        return TripResource::collection(
            $query->paginate($validated['per_page'] ?? 20)->withQueryString()
        );
    }

    public function show(Request $request, int $trip): TripDetailResource
    {
        return $this->detail($trip, $request->user());
    }

    /**
     * Pending trips the user may approve or reject (Trip::awaitingDecisionBy()):
     * all of them for approve-trips, a department head's own departments'
     * otherwise. Soonest first; ?per_page= (max 50).
     */
    public function approvals(Request $request): AnonymousResourceCollection
    {
        $validated = $request->validate(['per_page' => 'nullable|integer|min:1|max:50']);

        $trips = Trip::query()
            ->awaitingDecisionBy($request->user())
            ->with($this->cardRelations())
            ->withCount('passengers')
            ->orderBy('scheduled_date')
            ->orderBy('scheduled_start_time')
            ->orderBy('id')
            ->paginate($validated['per_page'] ?? 20)
            ->withQueryString();

        return TripResource::collection($trips);
    }

    public function approve(Request $request, Trip $trip): TripDetailResource
    {
        $this->states->approve($trip, $request->user());

        return $this->detail($trip->id, $request->user());
    }

    /** Needs rejection_reason; the requester sees it */
    public function reject(Request $request, Trip $trip): TripDetailResource
    {
        $this->states->reject($trip, $request->user(), $request->all());

        return $this->detail($trip->id, $request->user());
    }

    public function start(Request $request, Trip $trip): TripDetailResource
    {
        $this->states->start($trip, $request->user(), $request->all());

        return $this->detail($trip->id, $request->user());
    }

    public function complete(Request $request, Trip $trip): TripDetailResource
    {
        $this->states->complete($trip, $request->user(), $request->all());

        return $this->detail($trip->id, $request->user());
    }

    /**
     * Same JSON as the web trip page's map: available + position + stops,
     * or available: false with a reason.
     */
    public function vehicleLocation(Request $request, int $trip): JsonResponse
    {
        return response()->json($this->locations->forUser($trip, $request->user()));
    }

    /**
     * The trip with passengers, for a user who can see it (404 otherwise).
     */
    /**
     * Request a trip: the same rules and save as the web form (TripCreator),
     * and the approvers are notified. The trip starts as pending, without a
     * vehicle unless the user assigns vehicles.
     */
    public function store(StoreTripRequest $request, TripCreator $creator, TripNotifier $notifier): JsonResponse
    {
        $trip = $creator->create($request->validated(), $request->user());
        $notifier->requested($trip);

        return $this->detail($trip->id, $request->user())->response()->setStatusCode(201);
    }

    private function detail(int $tripId, User $user): TripDetailResource
    {
        $trip = Trip::query()
            ->visibleTo($user)
            ->with([
                ...$this->cardRelations(),
                // Being on the trip is what grants access, so people and stops
                // from another zone still show (see BelongsToZone)
                'passengers' => fn ($q) => $q->orderBy('id'),
                'passengers.user' => fn ($q) => $q->withoutGlobalScopes(),
                'passengers.pickupStop' => fn ($q) => $q->withoutGlobalScopes(),
                'passengers.dropoffStop' => fn ($q) => $q->withoutGlobalScopes(),
            ])
            ->withCount('passengers')
            ->findOrFail($tripId);

        return TripDetailResource::make($trip);
    }

    /**
     * What a trip card shows. Vehicles, drivers and routes are zone-scoped;
     * the trip's own visibility decides access, so the zone scope is skipped.
     */
    private function cardRelations(): array
    {
        return [
            'vehicle' => fn ($q) => $q->withoutGlobalScopes(),
            'vehicle.driver' => fn ($q) => $q->withoutGlobalScopes(),
            'vehicleRoute' => fn ($q) => $q->withoutGlobalScopes(),
            'requester' => fn ($q) => $q->withoutGlobalScopes()->select('id', 'name'),
            'department',
        ];
    }
}

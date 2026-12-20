<?php

namespace App\Models;

use App\Enums\TripStatus;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;

class Trip extends Model
{
    use HasFactory, SoftDeletes;

    /**
     * Real (non-Eloquent-attribute) transient properties: set by a caller right
     * before update(['vehicle_id' => ...]) so TripObserver::updating() can record
     * the true reassignment reason/notes atomically instead of patching the
     * assignment row in a second, separate write.
     */
    public ?string $pendingVehicleReassignReason = null;

    public ?string $pendingVehicleReassignNotes = null;

    /** Reason/notes for the next route change, read by TripObserver (see assignRoute()) */
    public ?string $pendingRouteReason = null;

    public ?string $pendingRouteNotes = null;

    protected $fillable = [
        'trip_number',
        'vehicle_route_id',
        'vehicle_id',
        'driver_id',
        'department_id',
        'requested_by',
        'approved_by',
        'approved_at',
        'trip_type',
        'team_number',
        'remarks',
        'logistics_details',
        'description',
        'schedule_type',
        'priority',
        'scheduled_date',
        'scheduled_start_time',
        'scheduled_end_time',
        'start_location',
        'end_location',
        'is_return',
        'is_completed',
        'is_recurring',
        'recurring_group_id',
        'recurring_start_date',
        'recurring_end_date',
        'original_trip_id',
        // start_time/end_time are back-filled automatically by TripObserver the moment
        // status flips to in_progress/is_completed becomes true (see TripObserver::updating()).
        // actual_start_time/actual_end_time are the same moment recorded explicitly by
        // startTrip()/completeTrip() below. Both pairs exist for historical reasons and
        // track in lockstep today — read start_time/end_time for duration math
        // (getTripDuration()), actual_start_time/actual_end_time for display.
        'start_time',
        'end_time',
        'actual_start_time',
        'actual_end_time',
        'odometer_start',
        'odometer_end',
        'actual_duration',
        'fuel_consumed',
        'fuel_cost',
        'other_costs',
        'total_cost',
        'status',
        'cancellation_reason',
        'cancellation_notes',
        'cancelled_by',
        'cancelled_at',
        'comments',
        'driver_rating',
        'vehicle_rating',
        'feedback',
        'rejection_reason',
        'notes',
        'trip_documents',
    ];

    protected function casts(): array
    {
        return [
            'trip_documents' => 'array',
            'is_return' => 'boolean',
            'is_completed' => 'boolean',
            'is_recurring' => 'boolean',
            'scheduled_date' => 'date:Y-m-d',
            'scheduled_start_time' => 'string',
            'scheduled_end_time' => 'string',
            'start_time' => 'datetime',
            'end_time' => 'datetime',
            'actual_start_time' => 'datetime',
            'actual_end_time' => 'datetime',
            'approved_at' => 'datetime',
            'odometer_start' => 'decimal:2',
            'odometer_end' => 'decimal:2',
            'distance_traveled' => 'decimal:2',
            'fuel_consumed' => 'decimal:2',
            'fuel_cost' => 'decimal:2',
            'other_costs' => 'decimal:2',
            'total_cost' => 'decimal:2',
        ];
    }

    // Relationships
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class)->withTrashed();
    }

    /**
     * A snapshot of the assigned vehicle's zone at assignment time, or the
     * requester's zone while no vehicle is assigned (see
     * TripObserver::zoneFor()) — not user-settable (deliberately
     * absent from $fillable), so it can't drift from the vehicle's zone at
     * the moment it was assigned without going through that snapshot logic.
     */
    public function zone(): BelongsTo
    {
        return $this->belongsTo(Zone::class);
    }

    public function driver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'driver_id');
    }

    public function vehicleRoute(): BelongsTo
    {
        return $this->belongsTo(VehicleRoute::class);
    }

    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    public function passengers(): HasMany
    {
        return $this->hasMany(TripPassenger::class);
    }

    /**
     * Vehicle assignment history
     */
    public function vehicleAssignments(): HasMany
    {
        return $this->hasMany(TripVehicleAssignment::class);
    }

    // Named to avoid colliding with the existing (legacy, unused) `feedback` text column/attribute.
    public function feedbackEntries(): HasMany
    {
        return $this->hasMany(TripFeedback::class);
    }

    /**
     * Current vehicle assignment
     */
    public function currentVehicleAssignment(): HasOne
    {
        return $this->hasOne(TripVehicleAssignment::class)->where('is_current', true)->latestOfMany('assigned_at');
    }

    /**
     * Selected stops for this trip
     */
    public function tripStops(): HasMany
    {
        return $this->hasMany(TripStop::class)->ordered();
    }

    /**
     * Destination stops (final stops) for this trip
     */
    public function destinationStops(): HasMany
    {
        return $this->hasMany(TripStop::class)->destinations()->ordered();
    }

    /**
     * Named cancelledByUser (not cancelledBy) so the eager-loaded relation
     * doesn't serialize to the same JSON key as the raw cancelled_by FK
     * column and silently overwrite it.
     */
    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    /**
     * Audit log for all trip changes
     */
    public function auditLogs(): HasMany
    {
        return $this->hasMany(TripAuditLog::class);
    }

    /**
     * Factories associated with this trip
     */
    public function factories(): BelongsToMany
    {
        return $this->belongsToMany(Factory::class, 'factory_trip')
            ->withTrashed() // history keeps deleted factories
            ->withTimestamps();
    }

    /**
     * Department headcount slots for this trip
     */
    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class, 'department_trip')
            ->withPivot('count')
            ->withTimestamps();
    }

    /**
     * Logistics assigned to this trip
     */
    public function logistics(): BelongsToMany
    {
        return $this->belongsToMany(Logistics::class, 'trip_logistics')
            ->withTimestamps();
    }

    /**
     * Route assignment history
     */
    public function routeAssignments(): HasMany
    {
        return $this->hasMany(TripRouteAssignment::class);
    }

    /**
     * Current route assignment
     */
    public function currentRouteAssignment(): HasOne
    {
        return $this->hasOne(TripRouteAssignment::class)->where('is_current', true)->latestOfMany('assigned_at');
    }

    // Get driver through vehicle relationship
    public function getDriverAttribute()
    {
        return $this->vehicle?->driver;
    }

    // Scopes

    /**
     * Visibility scope: users with the "view all" permission see every trip.
     * Everyone else (view-own-trips only) is restricted to trips they requested,
     * ride as a passenger on, or — for drivers — are assigned to via their vehicle.
     */
    public function scopeVisibleTo($query, User $user)
    {
        if ($user->can('view-trips')) {
            return $query;
        }

        return $query->where(function ($q) use ($user) {
            $q->where('requested_by', $user->id)
                ->orWhereHas('passengers', fn ($pq) => $pq->where('user_id', $user->id))
                ->orWhereHas('vehicle', fn ($vq) => $vq->where('driver_id', $user->id));

            // Department heads also see their departments' trips, to approve them
            if ($user->can('approve-department-trips')) {
                $q->orWhereIn('department_id', $user->headedDepartments()->select('id'));
            }
        });
    }

    /**
     * Pending trips $user may approve or reject: every one with approve-trips
     * or reject-trips, otherwise those of the departments they head (with
     * approve-department-trips), otherwise none. Same rule as
     * User::canApproveTrip() / canRejectTrip().
     */
    public function scopeAwaitingDecisionBy($query, User $user)
    {
        $query->where('status', TripStatus::Pending->value);

        if ($user->can('approve-trips') || $user->can('reject-trips')) {
            return $query;
        }

        if ($user->can('approve-department-trips')) {
            return $query->whereIn('department_id', $user->headedDepartments()->select('id'));
        }

        return $query->whereRaw('1 = 0');
    }

    public function scopePending($query)
    {
        return $query->where('status', TripStatus::Pending->value);
    }

    public function scopeApproved($query)
    {
        return $query->where('status', TripStatus::Approved->value);
    }

    public function scopeInProgress($query)
    {
        return $query->where('status', TripStatus::InProgress->value);
    }

    /**
     * The trips list's default order: in progress, then upcoming (pending,
     * approved, assigned; soonest first), then completed, then rejected and
     * cancelled (both latest first).
     */
    public function scopeListOrder($query)
    {
        $finished = TripStatus::valuesOf(TripStatus::Completed, TripStatus::Rejected, TripStatus::Cancelled);
        $finishedIn = implode(', ', array_fill(0, count($finished), '?'));

        return $query
            ->orderByRaw('CASE WHEN status = ? THEN 0 WHEN status = ? THEN 2 WHEN status IN (?, ?) THEN 3 ELSE 1 END', [
                TripStatus::InProgress->value,
                ...$finished,
            ])
            ->orderByRaw("CASE WHEN status IN ({$finishedIn}) THEN scheduled_date END DESC", $finished)
            ->orderByRaw("CASE WHEN status IN ({$finishedIn}) THEN scheduled_start_time END DESC", $finished)
            ->orderBy('scheduled_date')
            ->orderBy('scheduled_start_time')
            ->orderBy('id');
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', TripStatus::Completed->value);
    }

    public function scopeUpcoming($query)
    {
        return $query->whereIn('status', TripStatus::upcoming())
            ->where('scheduled_start', '>', now());
    }

    public function scopeToday($query)
    {
        return $query->whereDate('scheduled_start', today());
    }

    // Helper Methods
    /**
     * The next TRP-YYYYMMDD-NNNN number: one past today's highest, deleted
     * trips included (they keep their numbers, and trip_number is unique).
     */
    public function generateTripNumber(): string
    {
        $prefix = 'TRP-'.now()->format('Ymd').'-';
        $last = static::withTrashed()
            ->where('trip_number', 'like', $prefix.'%')
            ->orderByRaw('LENGTH(trip_number) DESC')
            ->orderByDesc('trip_number')
            ->value('trip_number');
        $next = $last ? (int) substr($last, strlen($prefix)) + 1 : 1;

        return $prefix.str_pad($next, 4, '0', STR_PAD_LEFT);
    }

    /**
     * Authoritative status-lifecycle check. This is the only source of truth for
     * which transitions are legal — controllers and other model methods must go
     * through this rather than re-implementing their own status checks.
     *
     * 'assigned' is a legacy intermediate status nothing currently sets, so
     * 'approved' transitions straight to 'in_progress' in practice.
     */
    public function canTransitionTo(TripStatus|string $newStatus): bool
    {
        $current = TripStatus::tryFrom((string) $this->status);
        $next = $newStatus instanceof TripStatus ? $newStatus : TripStatus::tryFrom($newStatus);

        return $current !== null && $next !== null && $current->canTransitionTo($next);
    }

    public function transitionTo(TripStatus|string $newStatus, array $attributes = [], ?string $reason = null): bool
    {
        if (! $this->canTransitionTo($newStatus)) {
            return false;
        }

        $newStatus = $newStatus instanceof TripStatus ? $newStatus->value : $newStatus;

        $oldStatus = $this->status;
        $this->update(array_merge($attributes, ['status' => $newStatus]));

        // Log the transition
        TripAuditLog::create([
            'trip_id' => $this->id,
            'user_id' => auth()->id(),
            'action' => 'status_changed',
            'old_values' => ['status' => $oldStatus],
            'new_values' => array_merge($attributes, ['status' => $newStatus]),
            'reason' => $reason,
        ]);

        return true;
    }

    public function cancel(string $reason, ?string $notes = null): bool
    {
        if (! $this->canTransitionTo(TripStatus::Cancelled)) {
            return false;
        }

        $this->update([
            'status' => TripStatus::Cancelled->value,
            'cancellation_reason' => $reason,
            'cancellation_notes' => $notes,
            'cancelled_by' => auth()->id(),
            'cancelled_at' => now(),
        ]);

        // Log the cancellation
        TripAuditLog::create([
            'trip_id' => $this->id,
            'user_id' => auth()->id(),
            'action' => 'cancelled',
            'old_values' => ['status' => $this->status],
            'new_values' => [
                'status' => TripStatus::Cancelled->value,
                'cancellation_reason' => $reason,
                'cancellation_notes' => $notes,
            ],
            'reason' => $notes,
        ]);

        return true;
    }

    public function assignLogistics(int $logisticsId, ?string $notes = null): void
    {
        if (! $this->logistics()->where('logistics_id', $logisticsId)->exists()) {
            $this->logistics()->attach($logisticsId, [
                'assigned_by' => auth()->id(),
                'assigned_at' => now(),
                'notes' => $notes,
            ]);

            // Log the assignment
            TripAuditLog::create([
                'trip_id' => $this->id,
                'user_id' => auth()->id(),
                'action' => 'logistics_assigned',
                'new_values' => ['logistics_id' => $logisticsId, 'notes' => $notes],
                'reason' => $notes,
            ]);
        }
    }

    public function unassignLogistics(int $logisticsId, ?string $reason = null): void
    {
        if ($this->logistics()->where('logistics_id', $logisticsId)->exists()) {
            $this->logistics()->detach($logisticsId);

            // Log the unassignment
            TripAuditLog::create([
                'trip_id' => $this->id,
                'user_id' => auth()->id(),
                'action' => 'logistics_unassigned',
                'old_values' => ['logistics_id' => $logisticsId],
                'reason' => $reason,
            ]);
        }
    }

    public function assignRoute(int $vehicleRouteId, ?string $reason = null, ?string $notes = null): void
    {
        // TripObserver records the route history (and the audit hook the change)
        $this->pendingRouteReason = $reason;
        $this->pendingRouteNotes = $notes;
        $this->update(['vehicle_route_id' => $vehicleRouteId]);
    }

    /**
     * Set trip stops based on selected destinations
     * If no destinations provided, uses the route's end location
     */
    public function setTripStops(array $stopIds = [], ?int $startStopId = null): void
    {
        // Clear existing stops
        $this->tripStops()->delete();

        $stops = [];

        // If start stop is provided, add it first
        if ($startStopId) {
            $stops[] = [
                'stop_id' => $startStopId,
                'stop_order' => 1,
                'is_destination' => false,
            ];
        }

        // Add selected destination stops
        if (! empty($stopIds)) {
            $order = $startStopId ? 2 : 1;
            foreach ($stopIds as $stopId) {
                $stops[] = [
                    'stop_id' => $stopId,
                    'stop_order' => $order++,
                    'is_destination' => true,
                ];
            }
        } else {
            // No destinations selected, use route's end location
            $routeEndStop = $this->getRouteEndStop();
            if ($routeEndStop) {
                $order = $startStopId ? 2 : 1;
                $stops[] = [
                    'stop_id' => $routeEndStop->id,
                    'stop_order' => $order,
                    'is_destination' => true,
                ];
            }
        }

        // Create trip stops
        foreach ($stops as $stopData) {
            $this->tripStops()->create($stopData);
        }

        // Log the stop assignment
        TripAuditLog::create([
            'trip_id' => $this->id,
            'user_id' => auth()->id(),
            'action' => 'stops_assigned',
            'new_values' => [
                'stop_ids' => $stopIds,
                'start_stop_id' => $startStopId,
                'auto_end_stop' => empty($stopIds),
            ],
        ]);
    }

    /**
     * Get the route's end stop (last stop in the route)
     */
    public function getRouteEndStop()
    {
        if ($this->currentRouteAssignment && $this->currentRouteAssignment->vehicleRoute) {
            return $this->currentRouteAssignment->vehicleRoute->routeStops()
                ->orderBy('stop_order', 'desc')
                ->first()?->stop;
        }

        return null;
    }

    /**
     * Get all destination stops for this trip
     */
    public function getDestinationStops()
    {
        return $this->destinationStops;
    }

    /**
     * Get the final destination stop
     */
    public function getFinalDestination()
    {
        return $this->destinationStops()->latest('stop_order')->first();
    }

    /**
     * Start the trip
     */
    public function startTrip(?float $odometerStart = null, ?string $startLocation = null): bool
    {
        if (! $this->canTransitionTo(TripStatus::InProgress)) {
            return false;
        }

        $this->update([
            'status' => TripStatus::InProgress->value,
            'actual_start_time' => now(),
            'odometer_start' => $odometerStart ?? $this->odometer_start,
            'start_location' => $startLocation ?? $this->start_location,
        ]);
        // `start_time` is back-filled by TripObserver when status turns 'in_progress'.

        // Log the trip start
        TripAuditLog::create([
            'trip_id' => $this->id,
            'user_id' => auth()->id(),
            'action' => 'trip_started',
            'new_values' => [
                'actual_start_time' => $this->actual_start_time,
                'odometer_start' => $this->odometer_start,
                'start_location' => $this->start_location,
            ],
        ]);

        return true;
    }

    /**
     * Complete the trip: records the final odometer/fuel/cost figures, marks the
     * trip completed/is_completed (end_time is back-filled by TripObserver), and
     * credits the assigned driver's lifetime distance/trip totals.
     */
    public function completeTrip(array $data = []): bool
    {
        if (! $this->canTransitionTo(TripStatus::Completed)) {
            return false;
        }

        $totalCost = ($data['fuel_cost'] ?? 0) + ($data['other_costs'] ?? 0);

        $this->update([
            'status' => TripStatus::Completed->value,
            'actual_end_time' => now(),
            'is_completed' => true,
            'odometer_end' => $data['odometer_end'] ?? $this->odometer_end,
            'fuel_consumed' => $data['fuel_consumed'] ?? $this->fuel_consumed,
            'fuel_cost' => $data['fuel_cost'] ?? $this->fuel_cost,
            'other_costs' => $data['other_costs'] ?? $this->other_costs,
            'total_cost' => $totalCost,
            'notes' => $data['notes'] ?? $this->notes,
            'end_location' => $data['end_location'] ?? $this->end_location,
        ]);

        // `distance_traveled` is a DB-generated column; refresh to read its new value.
        $this->refresh();

        if ($this->vehicle && $this->vehicle->driver && $this->distance_traveled) {
            $this->vehicle->driver->increment('total_distance_covered', $this->distance_traveled);
            $this->vehicle->driver->increment('total_trips_completed');
        }

        // Log the trip completion
        TripAuditLog::create([
            'trip_id' => $this->id,
            'user_id' => auth()->id(),
            'action' => 'trip_completed',
            'new_values' => [
                'actual_end_time' => $this->actual_end_time,
                'odometer_end' => $this->odometer_end,
                'total_cost' => $this->total_cost,
                'is_completed' => true,
            ],
        ]);

        return true;
    }

    /**
     * Set multiple departments for the trip
     */
    public function setMultipleDepartments(array $departmentIds): void
    {
        $this->update(['multiple_departments' => $departmentIds]);

        TripAuditLog::create([
            'trip_id' => $this->id,
            'user_id' => auth()->id(),
            'action' => 'departments_updated',
            'new_values' => ['departments' => $departmentIds],
        ]);
    }

    /**
     * Get all departments associated with this trip
     */
    public function getAllDepartments()
    {
        $departments = collect();

        // Add primary department
        if ($this->department) {
            $departments->push($this->department);
        }

        // Add multiple departments
        if ($this->multiple_departments) {
            $additionalDepartments = Department::whereIn('id', $this->multiple_departments)->get();
            $departments = $departments->merge($additionalDepartments);
        }

        return $departments->unique('id');
    }

    /**
     * Check if trip is a return trip
     */
    public function isReturnTrip(): bool
    {
        return $this->is_return;
    }

    /**
     * Get trip duration in hours
     */
    public function getTripDuration(): ?float
    {
        if ($this->start_time && $this->end_time) {
            return $this->start_time->diffInHours($this->end_time, true);
        }

        return null;
    }

    /**
     * Get trip type label
     */
    public function getTripTypeLabel(): string
    {
        return match ($this->trip_type) {
            'inspection' => 'Inspection',
            'pick-up' => 'Pick-up',
            'drop-off' => 'Drop-off',
            'training' => 'Training',
            'complaints' => 'Complaints',
            'CVV' => 'CVV',
            'Incident Inspection' => 'Incident Inspection',
            'officials' => 'Officials',
            'Assigned' => 'Assigned',
            default => 'General',
        };
    }

    public function isActive(): bool
    {
        return $this->status === TripStatus::InProgress->value;
    }

    /**
     * Another trip this trip's vehicle is still out on (in progress, from any
     * day), which has to be completed or cancelled before this one can start.
     * Null when the trip has no vehicle or the vehicle is free.
     */
    public function vehicleBusyWith(): ?self
    {
        if (! $this->vehicle_id) {
            return null;
        }

        return static::where('vehicle_id', $this->vehicle_id)
            ->whereKeyNot($this->id)
            ->where('status', TripStatus::InProgress->value)
            ->oldest('actual_start_time')
            ->first(['id', 'trip_number', 'vehicle_id', 'scheduled_date', 'actual_start_time']);
    }

    public function isCompleted(): bool
    {
        return $this->status === TripStatus::Completed->value;
    }

    public function getDurationInHours(): ?float
    {
        if ($this->actual_start && $this->actual_end) {
            return $this->actual_start->diffInHours($this->actual_end, true);
        }

        return null;
    }

    public function getStatusColorAttribute(): string
    {
        return TripStatus::tryFrom((string) $this->status)?->color() ?? 'gray';
    }

    public function getPriorityColorAttribute(): string
    {
        return match ($this->priority) {
            'urgent' => 'red',
            'high' => 'orange',
            'medium' => 'yellow',
            'low' => 'gray',
            default => 'gray',
        };
    }

    // Boot method to auto-generate trip number and audit logging
    protected static function boot()
    {
        parent::boot();

        static::creating(function ($trip) {
            if (empty($trip->trip_number)) {
                $trip->trip_number = $trip->generateTripNumber();
            }
        });

        static::updating(function ($trip) {
            $changes = $trip->getDirty();
            $excludeFields = ['updated_at']; // Fields we don't want to audit

            $auditableChanges = array_diff_key($changes, array_flip($excludeFields));

            if (! empty($auditableChanges)) {
                TripAuditLog::create([
                    'trip_id' => $trip->id,
                    'user_id' => auth()->id(), // null for console/queue/system operations
                    'action' => 'updated',
                    'old_values' => array_intersect_key($trip->getOriginal(), $auditableChanges),
                    'new_values' => $auditableChanges,
                ]);
            }
        });
    }
}

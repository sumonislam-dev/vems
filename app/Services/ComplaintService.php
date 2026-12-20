<?php

namespace App\Services;

use App\Models\Trip;
use App\Models\TripFeedback;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * The rules for filing and seeing complaints and feedback about a trip. The
 * web (TripFeedbackController) and the mobile API both call this class, so
 * a rule changed here applies to both.
 *
 * Handling a complaint (assign, resolve, close, reopen) stays in
 * TripFeedbackStateController: it is staff work on the web only.
 */
class ComplaintService
{
    public function __construct(private TripNotifier $notifier) {}

    /**
     * Save a complaint or feedback from $actor and notify the people who
     * assign complaints. A user without view-complaints may only file about
     * a trip they requested, rode on, or drove.
     *
     * @throws ValidationException
     */
    public function submit(User $actor, array $input): TripFeedback
    {
        abort_unless($actor->can('create-complaints'), 403);

        $validated = Validator::make($input, [
            'trip_id' => 'required|exists:trips,id',
            'type' => 'required|in:'.implode(',', array_keys(TripFeedback::TYPES)),
            'category' => 'required|in:'.implode(',', array_keys(TripFeedback::CATEGORIES)),
            'subject' => 'required|string|max:255',
            'description' => 'required|string',
            'driver_rating' => 'nullable|integer|min:1|max:5',
            'vehicle_rating' => 'nullable|integer|min:1|max:5',
            'priority' => 'nullable|in:'.implode(',', TripFeedback::PRIORITIES),
            'is_anonymous' => 'nullable|boolean',
        ])->validate();

        // `exists:trips,id` above only confirms the trip is real, not that
        // this user has anything to do with it — without this, anyone with
        // create-complaints could rate a driver/vehicle on a trip they never
        // requested, rode, or drove (ratings here feed User::average_rating).
        if (! $this->tripsFor($actor)->whereKey($validated['trip_id'])->exists()) {
            throw ValidationException::withMessages([
                'trip_id' => 'You can only submit feedback for a trip you requested, rode on, or drove.',
            ]);
        }

        $complaint = TripFeedback::create([
            ...$validated,
            'submitted_by' => $actor->id,
            'priority' => $validated['priority'] ?? 'low',
            'status' => 'open',
        ]);

        $this->notifier->complaintSubmitted($complaint);

        return $complaint;
    }

    /**
     * The trips $user may file about: every trip with view-complaints,
     * otherwise the ones they requested, rode on as a passenger, or drove.
     * (Like Trip::scopeVisibleTo()'s own-trips branch, but gated on
     * view-complaints instead of view-trips.)
     *
     * @return Builder<Trip>
     */
    public function tripsFor(User $user): Builder
    {
        return Trip::query()->when(! $user->can('view-complaints'), fn (Builder $query) => $query->where(fn ($q) => $q
            ->where('requested_by', $user->id)
            ->orWhereHas('passengers', fn ($pq) => $pq->where('user_id', $user->id))
            ->orWhereHas('vehicle', fn ($vq) => $vq->where('driver_id', $user->id))));
    }

    /** The submitter, or anyone with view-complaints */
    public function mayView(User $user, TripFeedback $complaint): bool
    {
        return $user->can('view-complaints') || (int) $complaint->submitted_by === (int) $user->id;
    }
}

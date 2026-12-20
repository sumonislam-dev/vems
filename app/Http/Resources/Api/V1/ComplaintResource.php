<?php

namespace App\Http\Resources\Api\V1;

use App\Models\TripFeedback;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * One complaint or feedback about a trip, with its handling status and,
 * once handled, the resolution notes. On an anonymous entry the submitter
 * is left out for everyone but the submitter
 * (TripFeedback::hideAnonymousSubmitterFrom(), called by the controller).
 *
 * @mixin TripFeedback
 */
class ComplaintResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'type' => $this->type,
            'category' => $this->category,
            'category_label' => TripFeedback::CATEGORIES[$this->category] ?? $this->category,
            'subject' => $this->subject,
            'description' => $this->description,
            'driver_rating' => $this->driver_rating,
            'vehicle_rating' => $this->vehicle_rating,
            'priority' => $this->priority,
            'status' => $this->status,
            'is_anonymous' => (bool) $this->is_anonymous,
            'is_mine' => (int) $this->getRawOriginal('submitted_by') === (int) $request->user()?->id,
            'trip' => $this->whenLoaded('trip', fn () => $this->trip ? [
                'id' => $this->trip->id,
                'trip_number' => $this->trip->trip_number,
                'scheduled_date' => $this->trip->scheduled_date?->toDateString(),
            ] : null),
            // Not loaded when hidden on an anonymous entry: always null then
            'submitter' => $this->relationLoaded('submitter') ? self::person($this->submitter) : null,
            'assignee' => $this->whenLoaded('assignee', fn () => self::person($this->assignee)),
            'resolver' => $this->whenLoaded('resolver', fn () => self::person($this->resolver)),
            'resolution_notes' => $this->resolution_notes,
            'resolved_at' => $this->resolved_at?->toIso8601String(),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }

    private static function person(?User $user): ?array
    {
        return $user ? ['id' => $user->id, 'name' => $user->name] : null;
    }
}

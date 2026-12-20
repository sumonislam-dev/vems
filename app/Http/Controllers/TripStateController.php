<?php

namespace App\Http\Controllers;

use App\Exceptions\TripActionException;
use App\Models\Trip;
use App\Models\TripRecurringGroup;
use App\Services\TripStateService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Routing\Controllers\Middleware;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Web endpoints for trip status changes. The rules live in TripStateService
 * (shared with the mobile API); this controller only turns the result into a
 * redirect with a flash message.
 */
class TripStateController extends Controller implements HasMiddleware
{
    public function __construct(private TripStateService $trips) {}

    public static function middleware(): array
    {
        return [
            // Department heads (approve-department-trips) may decide on their
            // own departments' trips — checked per trip in TripStateService
            new Middleware('permission:approve-trips|approve-department-trips', only: ['approve', 'bulkApprove']),
            new Middleware('permission:reject-trips|approve-department-trips', only: ['reject']),
            new Middleware('permission:edit-trips', only: ['cancel', 'cancelSeries']),
        ];
    }

    public function approve(Request $request, Trip $trip): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->trips->approve($trip, $request->user()),
            'Trip approved successfully!',
            'Failed to approve trip.',
        );
    }

    /**
     * Approve every trip_id given that is still pending. Trips already
     * approved/rejected/etc by someone else since the page loaded are
     * silently skipped.
     */
    public function bulkApprove(Request $request): RedirectResponse
    {
        $approvedCount = $this->trips->bulkApprove($request->all(), $request->user())->count();

        if ($approvedCount === 0) {
            return back()->with('error', 'No selected trips could be approved (already approved, rejected, or otherwise not pending).');
        }

        return back()->with('success', "{$approvedCount} trip(s) approved.");
    }

    public function reject(Request $request, Trip $trip): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->trips->reject($trip, $request->user(), $request->all()),
            'Trip rejected.',
            'Failed to reject trip.',
        );
    }

    public function start(Request $request, Trip $trip): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->trips->start($trip, $request->user(), $request->all()),
            'Trip started successfully!',
            'Failed to start trip.',
        );
    }

    public function complete(Request $request, Trip $trip): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->trips->complete($trip, $request->user(), $request->all()),
            'Trip completed successfully!',
            'Failed to complete trip.',
        );
    }

    public function cancel(Request $request, Trip $trip): RedirectResponse
    {
        return $this->attempt(
            fn () => $this->trips->cancel($trip, $request->user(), $request->all()),
            'Trip cancelled.',
            'Failed to cancel trip.',
        );
    }

    /**
     * Cancel every trip in a recurring series that's still cancellable.
     * Trips already in_progress/completed/cancelled/rejected are left alone.
     */
    public function cancelSeries(Request $request, TripRecurringGroup $group): RedirectResponse
    {
        $cancelledCount = $this->trips->cancelSeries($group, $request->user(), $request->all())->count();

        if ($cancelledCount === 0) {
            return back()->with('error', 'No trips in this series could be cancelled (already in progress, completed, rejected, or cancelled).');
        }

        return back()->with('success', "{$cancelledCount} trip(s) in the series cancelled.");
    }

    /**
     * Run one trip action and turn the outcome into a redirect: the rule's
     * own message when the rules refuse it, a general message when something
     * unexpected fails. 403s and validation errors go to Laravel as usual.
     */
    private function attempt(callable $action, string $success, string $failure): RedirectResponse
    {
        try {
            $action();
        } catch (ValidationException|HttpExceptionInterface|AuthorizationException $e) {
            throw $e;
        } catch (TripActionException $e) {
            return back()->with('error', $e->getMessage());
        } catch (\Exception $e) {
            report($e);

            return back()->with('error', $failure);
        }

        return back()->with('success', $success);
    }
}

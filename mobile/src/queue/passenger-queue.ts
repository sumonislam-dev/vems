import Storage from 'expo-sqlite/kv-store';
import { create } from 'zustand';

import { ApiError } from '@/api/client';
import { attendanceTodayKey } from '@/api/endpoints/attendance';
import { recordPassenger, type PassengerAction, type PassengerActionBody } from '@/api/endpoints/passengers';
import { tripQueryKey } from '@/api/endpoints/trips';
import { queryClient } from '@/api/query-client';
import type { PassengerStatus, TripDetail, TripPassenger } from '@/api/types';

/**
 * The offline retry queue for passenger check-in, check-out and no-show
 * (MOBILE_APP_DEVELOPMENT.md §7.5).
 *
 * A tap is saved here first, then sent. Saved on the phone (SQLite), so a
 * lost connection or a closed app loses nothing; sent in the order tapped.
 *  - Sent: removed, and the trip on screen updated with the server's answer.
 *  - No connection, timeout, server error: kept, and tried again when the
 *    network comes back, the app returns to the front, or every 30 seconds.
 *  - Refused by the server (already checked in, not allowed, ...): removed
 *    and listed in `failed` with the server's message, for the user to see.
 * Every action carries an idempotency_key made at the tap, so a resend of
 * something that did reach the server returns the first result.
 */

export type QueuedAction = {
  /** The idempotency_key, also the item's id */
  key: string;
  /** Whose tap it was: only sent while that user is logged in */
  userId: number;
  tripId: number;
  passengerId: number;
  passengerName: string;
  action: PassengerAction;
  body: PassengerActionBody;
  attempts: number;
};

export type FailedAction = QueuedAction & { message: string };

type QueueState = {
  items: QueuedAction[];
  failed: FailedAction[];
  syncing: boolean;
};

const STORAGE_KEY = 'vems.passenger-queue';

/** The passenger's status once the action is through (shown while it waits) */
export const RESULT_STATUS: Record<PassengerAction, PassengerStatus> = {
  check_in: 'boarded',
  check_out: 'completed',
  no_show: 'no_show',
};

export const usePassengerQueue = create<QueueState>(() => ({ items: loadItems(), failed: [], syncing: false }));

/** Save a tap and start sending it. Returns at once; the row shows it as waiting. */
export function enqueuePassengerAction(item: Omit<QueuedAction, 'attempts'>): void {
  setItems((items) => [...items, { ...item, attempts: 0 }]);
  void syncQueue(item.userId);
}

let chain: Promise<void> = Promise.resolve();

/**
 * Send this user's waiting actions, in order. Calls queue up behind a run
 * that is already going, so each item is sent once at a time.
 */
export function syncQueue(userId: number): Promise<void> {
  const run = chain.then(() => drain(userId));
  chain = run.catch(() => undefined);

  return run;
}

export function dismissFailed(key: string): void {
  usePassengerQueue.setState((state) => ({ failed: state.failed.filter((item) => item.key !== key) }));
}

/** On log out: forget this user's waiting actions */
export function clearQueueFor(userId: number): void {
  setItems((items) => items.filter((item) => item.userId !== userId));
  usePassengerQueue.setState((state) => ({ failed: state.failed.filter((item) => item.userId !== userId) }));
}

/** On a change of server: the waiting actions belong to the old one */
export function clearQueue(): void {
  setItems(() => []);
  usePassengerQueue.setState({ failed: [] });
}

async function drain(userId: number): Promise<void> {
  const waiting = usePassengerQueue.getState().items.filter((item) => item.userId === userId);
  if (waiting.length === 0) return;

  usePassengerQueue.setState({ syncing: true });
  const touchedTrips = new Set<number>();

  try {
    for (const item of waiting) {
      touchedTrips.add(item.tripId);
      try {
        const result = await recordPassenger(item.tripId, item.passengerId, item.action, item.body);
        removeItem(item.key);
        applyToTrip(item.tripId, result.data);
      } catch (error) {
        if (isRetryable(error)) {
          // Keep it, and everything after it, in order for the next try
          setItems((items) => items.map((queued) => (queued.key === item.key ? { ...queued, attempts: queued.attempts + 1 } : queued)));
          break;
        }

        removeItem(item.key);
        const message = error instanceof Error ? error.message : 'Something went wrong.';
        usePassengerQueue.setState((state) => ({ failed: [...state.failed, { ...item, message }] }));
      }
    }
  } finally {
    usePassengerQueue.setState({ syncing: false });
    // Reload the trips from the server: other fields (counts, actions) may have changed
    for (const tripId of touchedTrips) {
      void queryClient.invalidateQueries({ queryKey: tripQueryKey(tripId) });
    }
    if (touchedTrips.size > 0) {
      // A check-in can open the user's own attendance day, a check-out close a trip on Home
      void queryClient.invalidateQueries({ queryKey: ['trips'] });
      void queryClient.invalidateQueries({ queryKey: attendanceTodayKey });
    }
  }
}

/**
 * Worth trying again later: no connection, timeout, rate limit, server
 * error, or the login expired (the same user can log in again). Anything
 * else (403, 404, 422) is the server's final answer.
 */
function isRetryable(error: unknown): boolean {
  if (!(error instanceof ApiError)) return true;

  return error.status === 0 || error.status === 401 || error.status === 408 || error.status === 429 || error.status >= 500;
}

/** Put the server's copy of the passenger into the cached trip, so the screen updates at once */
function applyToTrip(tripId: number, passenger: TripPassenger): void {
  queryClient.setQueryData<TripDetail>(tripQueryKey(tripId), (trip) =>
    trip ? { ...trip, passengers: trip.passengers.map((row) => (row.id === passenger.id ? passenger : row)) } : trip,
  );
}

function removeItem(key: string): void {
  setItems((items) => items.filter((item) => item.key !== key));
}

function setItems(update: (items: QueuedAction[]) => QueuedAction[]): void {
  const items = update(usePassengerQueue.getState().items);
  Storage.setItemSync(STORAGE_KEY, JSON.stringify(items));
  usePassengerQueue.setState({ items });
}

function loadItems(): QueuedAction[] {
  try {
    const saved = Storage.getItemSync(STORAGE_KEY);

    return saved ? (JSON.parse(saved) as QueuedAction[]) : [];
  } catch {
    return [];
  }
}

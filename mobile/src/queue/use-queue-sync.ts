import * as Network from 'expo-network';
import { useEffect } from 'react';
import { AppState } from 'react-native';

import { syncQueue, usePassengerQueue } from '@/queue/passenger-queue';

const RETRY_EVERY_MS = 30_000;

/**
 * Sends the logged-in user's waiting passenger actions: at start, when the
 * network comes back, when the app returns to the front, and every 30
 * seconds while some are waiting. Mounted once, in the root layout.
 */
export function useQueueSync(userId: number | undefined): void {
  useEffect(() => {
    if (userId === undefined) return;

    const sync = () => {
      if (usePassengerQueue.getState().items.some((item) => item.userId === userId)) {
        void syncQueue(userId);
      }
    };

    sync();
    const network = Network.addNetworkStateListener((state) => {
      if (state.isConnected) sync();
    });
    const appState = AppState.addEventListener('change', (state) => {
      if (state === 'active') sync();
    });
    const timer = setInterval(sync, RETRY_EVERY_MS);

    return () => {
      network.remove();
      appState.remove();
      clearInterval(timer);
    };
  }, [userId]);
}

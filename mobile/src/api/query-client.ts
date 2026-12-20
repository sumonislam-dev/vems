import { focusManager, QueryClient } from '@tanstack/react-query';
import { AppState, Platform } from 'react-native';

import { ApiError } from '@/api/client';

export const queryClient = new QueryClient({
  defaultOptions: {
    queries: {
      staleTime: 30_000,
      // Retry network and server errors, never a 4xx: it would fail the same way
      retry: (failureCount, error) =>
        failureCount < 2 && !(error instanceof ApiError && error.status >= 400 && error.status < 500),
    },
  },
});

// Refetch stale data when the app comes back to the foreground
AppState.addEventListener('change', (state) => {
  if (Platform.OS !== 'web') {
    focusManager.setFocused(state === 'active');
  }
});

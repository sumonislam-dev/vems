import * as Device from 'expo-device';
import * as SecureStore from 'expo-secure-store';
import { create } from 'zustand';

import { ApiError, setApiToken, setUnauthorizedHandler } from '@/api/client';
import * as authApi from '@/api/endpoints/auth';
import { queryClient } from '@/api/query-client';
import type { Profile, User } from '@/api/types';
import { clearQueueFor } from '@/queue/passenger-queue';
import { serverUrl } from '@/server/server';

/**
 * Who is logged in. The token lives only in the encrypted SecureStore (never
 * AsyncStorage); the profile (user, roles, permissions) is loaded from
 * /auth/me on every start, so permission changes on the server apply after a
 * restart.
 *
 * status:
 *   loading    reading the saved token (the splash screen stays up)
 *   signedOut  no token, or the server rejected it
 *   signedIn   token and profile loaded
 *   offline    a token is saved but the server could not be reached; retry
 */
type Status = 'loading' | 'signedOut' | 'signedIn' | 'offline';

type AuthState = {
  status: Status;
  user: User | null;
  roles: string[];
  permissions: string[];
  restore: () => Promise<void>;
  signIn: (login: string, password: string) => Promise<void>;
  signOut: () => Promise<void>;
  clearSession: () => Promise<void>;
};

const TOKEN_KEY = 'vems.token';

const signedOut = { status: 'signedOut' as const, user: null, roles: [], permissions: [] };

export const useAuth = create<AuthState>((set, get) => ({
  status: 'loading',
  user: null,
  roles: [],
  permissions: [],

  restore: async () => {
    const token = await SecureStore.getItemAsync(TOKEN_KEY);
    if (token && !serverUrl()) {
      // A login without a server to use it on: the login screen asks for one
      await get().clearSession();
      return;
    }
    if (!token) {
      set(signedOut);
      return;
    }

    setApiToken(token);
    try {
      set({ status: 'signedIn', ...profileState(await authApi.me()) });
    } catch (error) {
      if (error instanceof ApiError && error.isNetworkError) {
        set({ status: 'offline' });
      } else {
        await get().clearSession();
      }
    }
  },

  signIn: async (login, password) => {
    const response = await authApi.login(login.trim(), password, deviceName());
    await SecureStore.setItemAsync(TOKEN_KEY, response.token);
    setApiToken(response.token);
    set({ status: 'signedIn', ...profileState(response) });
  },

  /**
   * Log out on the server too, so this phone's token (and push) stops
   * working. Passenger actions still waiting to sync are dropped (the
   * profile screen warns first). An expired login (clearSession) keeps
   * them, to send once the same user logs in again.
   */
  signOut: async () => {
    const userId = get().user?.id;
    if (userId !== undefined) clearQueueFor(userId);
    try {
      await authApi.logout();
    } catch {
      // Offline or already expired: forget the token on the phone anyway
    }
    await get().clearSession();
  },

  /** Forget everything on the phone */
  clearSession: async () => {
    setApiToken(null);
    await SecureStore.deleteItemAsync(TOKEN_KEY);
    queryClient.clear();
    set(signedOut);
  },
}));

// The server rejected the token (expired, revoked, account deactivated)
setUnauthorizedHandler(() => {
  void useAuth.getState().clearSession();
});

function profileState(profile: Profile) {
  return { user: profile.user, roles: profile.roles, permissions: profile.permissions };
}

/** Shown in the user's list of logins, so they can tell their phones apart */
function deviceName(): string {
  return Device.deviceName ?? Device.modelName ?? 'Phone';
}

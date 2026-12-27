import Storage from 'expo-sqlite/kv-store';
import { create } from 'zustand';

/**
 * Which VEMS server the app talks to.
 *
 * Release builds have it built in (EXPO_PUBLIC_API_URL, set per profile in
 * eas.json: https://vems.rsc-bd.org), so users go straight to the login
 * screen. "Change" on the login screen saves a different one on the phone
 * (testers, or a new domain before every phone has the update); a saved
 * address wins over the built-in one. Choosing the built-in address again
 * removes the saved one, so the phone follows later builds and updates.
 *
 * Development reads EXPO_PUBLIC_API_URL from mobile/.env (restart the
 * bundler after changing it). Read with static dot notation so Expo inlines it.
 *
 * Release builds fall back to RELEASE_SERVER when the variable is missing:
 * `eas update` doesn't read eas.json's `env`, so an over-the-air update
 * published without it must not leave phones without a server.
 */
const RELEASE_SERVER = 'https://vems.rsc-bd.org';

export const BUILT_IN_SERVER = cleanBuiltIn(process.env.EXPO_PUBLIC_API_URL) ?? (__DEV__ ? null : RELEASE_SERVER);

const STORAGE_KEY = 'vems.server';

type ServerState = { url: string | null };

export const useServer = create<ServerState>(() => ({ url: loadSaved() ?? BUILT_IN_SERVER }));

/** The server's address, without /api/v1, or null when none is set */
export function serverUrl(): string | null {
  return useServer.getState().url;
}

export function saveServer(url: string): void {
  if (url === BUILT_IN_SERVER) {
    Storage.removeItemSync(STORAGE_KEY);
  } else {
    Storage.setItemSync(STORAGE_KEY, url);
  }
  useServer.setState({ url });
}

/** For showing: "vems.rsc-bd.org", with the scheme only when it isn't https */
export function serverLabel(url: string | null): string {
  return url ? url.replace(/^https:\/\//, '') : 'no server set';
}

/**
 * Turns what was typed ("vems.rsc-bd.org", "https://vems.rsc-bd.org/api/v1/")
 * into the address the app uses. https is added when no scheme is typed;
 * plain http is allowed only in development, since Android release builds
 * refuse it anyway.
 */
export function normalizeServer(input: string): { url: string } | { error: string } {
  let value = input.trim().replace(/\s+/g, '');
  if (!value) {
    return { error: 'Enter the server address, for example vems.rsc-bd.org.' };
  }
  if (!/^[a-z][a-z0-9+.-]*:\/\//i.test(value)) {
    value = `https://${value}`;
  }

  const match = /^(https?):\/\/([a-z0-9.-]+(?::\d{1,5})?)(\/[^?#]*)?$/i.exec(value);
  const host = match?.[2].toLowerCase();
  if (!match || !host || !(host.includes('.') || host.startsWith('localhost'))) {
    return { error: "That isn't a web address. Enter it like vems.rsc-bd.org." };
  }

  const scheme = match[1].toLowerCase();
  if (scheme === 'http' && !__DEV__) {
    return { error: 'Use a secure address (https://).' };
  }

  const path = (match[3] ?? '').replace(/\/+$/, '').replace(/\/api(\/v1)?$/i, '');

  return { url: `${scheme}://${host}${path}` };
}

function cleanBuiltIn(value: string | undefined): string | null {
  const url = value?.trim().replace(/\/+$/, '');

  return url ? url : null;
}

function loadSaved(): string | null {
  try {
    return Storage.getItemSync(STORAGE_KEY);
  } catch {
    return null;
  }
}

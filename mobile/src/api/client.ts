import * as Application from 'expo-application';

import { API_URL } from '@/config';

/**
 * The one way the app talks to the API: base URL, bearer token, JSON, the
 * app version header, a timeout, and errors turned into ApiError with the
 * server's message. A 401 from any request ends the session.
 */

const TIMEOUT_MS = 20_000;

export class ApiError extends Error {
  constructor(
    message: string,
    /** HTTP status; 0 when the server could not be reached */
    public readonly status: number,
    /** Laravel validation errors, by field */
    public readonly errors: Record<string, string[]> = {},
  ) {
    super(message);
    this.name = 'ApiError';
  }

  /** The first message for a field, for showing under an input */
  fieldError(field: string): string | undefined {
    return this.errors[field]?.[0];
  }

  get isNetworkError(): boolean {
    return this.status === 0;
  }
}

let token: string | null = null;
let onUnauthorized: (() => void) | null = null;

export function setApiToken(value: string | null): void {
  token = value;
}

/** Called once by the auth store: what to do when the server rejects the token */
export function setUnauthorizedHandler(handler: () => void): void {
  onUnauthorized = handler;
}

type RequestOptions = {
  method?: 'GET' | 'POST' | 'PUT' | 'DELETE';
  body?: unknown;
  query?: Record<string, string | number | boolean | undefined | null>;
};

export async function api<T>(path: string, { method = 'GET', body, query }: RequestOptions = {}): Promise<T> {
  if (!API_URL) {
    throw new ApiError('The app has no API address. Set EXPO_PUBLIC_API_URL in mobile/.env.', 0);
  }

  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), TIMEOUT_MS);

  let response: Response;
  try {
    response = await fetch(`${API_URL}/api/v1${path}${queryString(query)}`, {
      method,
      signal: controller.signal,
      headers: {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        'X-App-Version': Application.nativeApplicationVersion ?? 'dev',
        ...(token ? { Authorization: `Bearer ${token}` } : {}),
      },
      body: body === undefined ? undefined : JSON.stringify(body),
    });
  } catch (error) {
    if (__DEV__) {
      console.warn(`API ${method} ${API_URL}/api/v1${path} failed:`, error);
    }
    throw new ApiError("Can't reach VEMS. Check your internet connection and try again.", 0);
  } finally {
    clearTimeout(timeout);
  }

  if (response.status === 204) {
    return undefined as T;
  }

  const data = await response.json().catch(() => null);

  if (!response.ok) {
    if (response.status === 401 && token) {
      onUnauthorized?.();
    }

    throw new ApiError(data?.message ?? defaultMessage(response.status), response.status, data?.errors ?? {});
  }

  return data as T;
}

function queryString(query: RequestOptions['query']): string {
  const params = Object.entries(query ?? {})
    .filter(([, value]) => value !== undefined && value !== null && value !== '')
    .map(([key, value]) => `${encodeURIComponent(key)}=${encodeURIComponent(String(value))}`);

  return params.length ? `?${params.join('&')}` : '';
}

function defaultMessage(status: number): string {
  if (status === 401) return 'Your session has ended. Please log in again.';
  if (status === 403) return "You don't have permission to do that.";
  if (status === 404) return 'Not found.';
  if (status === 429) return 'Too many attempts. Wait a minute and try again.';
  if (status >= 500) return 'Something went wrong on the server. Try again later.';

  return 'Something went wrong. Try again.';
}

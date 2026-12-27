import { ApiError } from '@/api/client';
import { serverLabel } from '@/server/server';

const TIMEOUT_MS = 15_000;

/**
 * Checks that $url is a VEMS server (GET /api/v1/ping answers
 * {"app":"vems"}) before the app saves it. Throws ApiError with a message
 * for the user otherwise.
 */
export async function checkServer(url: string): Promise<void> {
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), TIMEOUT_MS);

  let response: Response;
  try {
    response = await fetch(`${url}/api/v1/ping`, {
      headers: { Accept: 'application/json' },
      signal: controller.signal,
    });
  } catch {
    throw new ApiError(`Can't reach ${serverLabel(url)}. Check the address and your internet connection.`, 0);
  } finally {
    clearTimeout(timeout);
  }

  const body: unknown = response.ok ? await response.json().catch(() => null) : null;
  if (!body || typeof body !== 'object' || (body as { app?: unknown }).app !== 'vems') {
    throw new ApiError(`${serverLabel(url)} isn't a VEMS server. Check the address.`, response.status);
  }
}

import type { AppType } from '@kanbai/server';
import { hc } from 'hono/client';

/** Typed client of the KanbAI API. Only the server's types are imported, never its code. */
export type ApiClient = ReturnType<typeof hc<AppType>>;

/**
 * Creates the API client. The web app is served by the API server, so `baseUrl` defaults to the
 * page origin; tests pass their own `fetch`.
 */
export function createApiClient(
  baseUrl: string = window.location.origin,
  options: { fetch?: typeof fetch } = {},
): ApiClient {
  return hc<AppType>(baseUrl, options);
}

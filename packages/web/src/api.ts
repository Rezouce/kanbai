import type { AppType } from '@kanbai/server';
import { hc } from 'hono/client';
import { z } from 'zod';

/** Typed client of the KanbAI API. Only the server's types are imported, never its code. */
export type ApiClient = ReturnType<typeof hc<AppType>>;

/**
 * Creates the API client. The web app is served by the API server (or by the Vite dev server,
 * which proxies `/api`), so `baseUrl` defaults to the page origin; tests pass their own `fetch`.
 */
export function createApiClient(
  baseUrl: string = window.location.origin,
  options: { fetch?: typeof fetch } = {},
): ApiClient {
  return hc<AppType>(baseUrl, options);
}

/** Error body of every API failure: `{ "error": { "code", "message", "details" } }`. */
const errorBodySchema = z.object({
  error: z.object({
    code: z.string(),
    message: z.string(),
    details: z.unknown().optional(),
  }),
});

/** Code of an `ApiError` raised when the server cannot be reached. */
export const NETWORK_ERROR = 'network-error';
/** Code of an `ApiError` raised when a failed response has no KanbAI error body. */
export const UNEXPECTED_RESPONSE = 'unexpected-response';

/** What `ApiError.fromResponse` reads of a response (a `Response`, or the typed one of `hc`). */
export interface ResponseLike {
  readonly status: number;
  readonly statusText: string;
  json(): Promise<unknown>;
}

/** A failed API call, as answered by the server. `status` is 0 when no response came back. */
export class ApiError extends Error {
  override readonly name = 'ApiError';
  readonly status: number;
  readonly code: string;
  readonly details: unknown;

  constructor(status: number, code: string, message: string, details?: unknown) {
    super(message);
    this.status = status;
    this.code = code;
    this.details = details;
  }

  /**
   * A business refusal of the server (404, 409 or 422, as its `refusalStatus` answers them):
   * nothing was written on the forge. `forge-not-found`, the one forge error answered with one of
   * these statuses (404), is not one: a forge error may come after a part of a write.
   */
  get isRefusal(): boolean {
    const refusalStatus = this.status === 404 || this.status === 409 || this.status === 422;
    return refusalStatus && this.code !== 'forge-not-found';
  }

  /**
   * The command that logs the user in again, for forge authentication errors (401
   * `forge-auth`, `details.login`: `gh auth login --hostname <host>` or
   * `glab auth login --hostname <host>`). Null otherwise.
   */
  get loginCommand(): string | null {
    if (this.status !== 401 && this.code !== 'forge-auth') return null;
    const login = z.object({ login: z.string().min(1) }).safeParse(this.details);
    return login.success ? login.data.login : null;
  }

  /** Builds the error of a non-2xx response from its JSON error body. */
  static async fromResponse(response: ResponseLike): Promise<ApiError> {
    let body: unknown = undefined;
    try {
      body = await response.json();
    } catch {
      // Not JSON: reported below as an unexpected response.
    }
    const parsed = errorBodySchema.safeParse(body);
    if (!parsed.success) {
      return new ApiError(
        response.status,
        UNEXPECTED_RESPONSE,
        `The server answered ${String(response.status)} ${response.statusText}.`.trim(),
      );
    }
    const { code, message, details } = parsed.data.error;
    return new ApiError(response.status, code, message, details);
  }

  /**
   * The error of a call that threw: kept when already an `ApiError`; a network error when `fetch`
   * failed (a `TypeError`); else an unexpected response (a success body that is not JSON).
   */
  static from(error: unknown): ApiError {
    if (error instanceof ApiError) return error;
    if (error instanceof TypeError) {
      return new ApiError(
        0,
        NETWORK_ERROR,
        'The KanbAI server cannot be reached. Is `kanbai serve` still running?',
      );
    }
    return new ApiError(
      0,
      UNEXPECTED_RESPONSE,
      'The server answered something KanbAI cannot read.',
    );
  }
}

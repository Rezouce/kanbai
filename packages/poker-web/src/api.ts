import type { PokerAppType } from '@kanbai/poker-server';
import type { ErrorBody } from '@kanbai/poker-server/protocol';
import { hc } from 'hono/client';
import { z } from 'zod';

/** Typed client of the room's API. Only the server's types are imported, never its code. */
export type PokerClient = ReturnType<typeof hc<PokerAppType>>;

export type HostApi = PokerClient['api']['host'];

export function createPokerClient(baseUrl: string = location.origin): PokerClient {
  // The room refuses a POST without this header: a form posted from another site cannot set it.
  return hc<PokerAppType>(baseUrl, { headers: { 'x-poker-request': '1' } });
}

const errorBodySchema = z.object({
  error: z.object({ code: z.string(), message: z.string() }),
}) satisfies z.ZodType<ErrorBody>;

export class ApiError extends Error {
  constructor(
    readonly status: number,
    readonly code: string,
    message: string,
  ) {
    super(message);
  }
}

export interface Answer {
  readonly ok: boolean;
  readonly status: number;
  json(): Promise<unknown>;
}

/** The responses of a route that are not its `{ error }` body. */
export type Success<R> = Exclude<R, { json(): Promise<ErrorBody> }>;

function succeeded<R extends Answer>(response: R): response is Success<R> {
  return response.ok;
}

/**
 * Waits for a request of the typed client and gives its success response. No answer becomes an
 * `offline` `ApiError`; an error answer, the `ApiError` of its `{ error }` body.
 */
export async function send<R extends Answer>(request: Promise<R>): Promise<Success<R>> {
  let response: R;
  try {
    response = await request;
  } catch {
    throw new ApiError(0, 'offline', 'The poker server does not answer.');
  }
  if (succeeded(response)) return response;
  const body = errorBodySchema.safeParse(await response.json().catch(() => null));
  throw body.success
    ? new ApiError(response.status, body.data.error.code, body.data.error.message)
    : new ApiError(response.status, 'error', `The server answered ${String(response.status)}.`);
}

import {
  DECK,
  type DetailsState,
  type Lobby,
  type RoomSnapshot,
  type SeatResponse,
  type TaskDetails,
  type TaskSummary,
} from '@kanbai/poker-server/protocol';
import { z } from 'zod';
import { CliError, EXIT_CODES, UsageError, refuse } from './errors.js';

/*
 * The `kanbai poker` commands reach a running poker room over HTTP, as its web app does. The
 * room is the authority: its answers are validated here, never trusted as they come.
 */

const REQUEST_TIMEOUT_MS = 10_000;

const taskSummarySchema = z.object({
  ref: z.string(),
  host: z.string(),
  path: z.string(),
  number: z.number(),
  title: z.string(),
  url: z.string(),
  type: z.string().nullable(),
  priority: z.string(),
  estimate: z.number().nullable(),
  missingStoryPoints: z.boolean(),
}) satisfies z.ZodType<TaskSummary>;

const cardSchema = z.enum(DECK);

const playerSchema = z.object({
  id: z.string(),
  name: z.string(),
  avatar: z.string(),
  online: z.boolean(),
  spectator: z.boolean(),
  voted: z.boolean(),
  card: cardSchema.nullable(),
  hits: z.number(),
  // Rooms older than AI players send neither.
  ai: z.boolean().default(false),
  reason: z.string().nullable().default(null),
});

const lobbySchema = z.object({
  open: z.boolean(),
  name: z.string().nullable(),
  playerCount: z.number(),
}) satisfies z.ZodType<Lobby>;

const snapshotSchema = z.object({
  open: z.boolean(),
  name: z.string().nullable(),
  phase: z.enum(['voting', 'revealed']),
  round: z.number(),
  autoReveal: z.boolean(),
  task: taskSummarySchema.nullable(),
  queue: z.array(taskSummarySchema),
  queueVersion: z.number(),
  decisionCount: z.number(),
  players: z.array(playerSchema),
  decisions: z.array(z.object({ task: taskSummarySchema, points: z.number(), at: z.string() })),
  timerEndsAt: z.string().nullable(),
}) satisfies z.ZodType<RoomSnapshot>;

const taskDetailsSchema = taskSummarySchema.extend({
  status: z.string(),
  assignee: z.object({ login: z.string(), name: z.string().nullable() }).nullable(),
  description: z.string(),
  definitionOfDone: z.string().nullable(),
  uploadsUrl: z.string().nullable(),
  types: z.array(z.string()),
}) satisfies z.ZodType<TaskDetails>;

const detailsStateSchema = z
  .object({
    ref: z.string(),
    details: taskDetailsSchema.nullable(),
    loading: z.boolean(),
    error: z.string().nullable(),
  })
  .nullable() satisfies z.ZodType<DetailsState | null>;

const joinSchema = z.object({
  playerId: z.string().min(1),
});
const seatSchema = z.object({
  playerId: z.string(),
  name: z.string(),
  ai: z.boolean(),
  expiresAt: z.string().nullable(),
}) satisfies z.ZodType<SeatResponse>;
const errorSchema = z.object({ error: z.object({ code: z.string(), message: z.string() }) });

/**
 * Only the join request receives the invitation. Never echo link fragments in output.
 */
export function resolvePokerUrl(
  option: string | undefined,
  env: Readonly<Record<string, string | undefined>>,
): { url: string; invite: string | null } {
  const raw = option?.trim() || env.KANBAI_POKER_URL?.trim() || '';
  if (raw === '') {
    throw new UsageError(
      'poker-url-missing',
      'Give the poker room with --url <url>, or set KANBAI_POKER_URL.',
    );
  }
  let url: URL;
  try {
    url = new URL(raw);
  } catch {
    throw new UsageError('invalid-poker-url', 'Give a valid poker team link.');
  }
  if (url.protocol !== 'http:' && url.protocol !== 'https:') {
    throw new UsageError('invalid-poker-url', 'The poker room URL must be http or https.');
  }
  return {
    url: `${url.origin}${url.pathname.replace(/\/+$/, '')}`,
    invite: new URLSearchParams(url.hash.slice(1)).get('invite'),
  };
}

/**
 * The seat's token from `--token`, else `KANBAI_POKER_TOKEN`, or null. KanbAI stores no token:
 * `kanbai poker join` prints it, and the caller hands it to the next commands.
 */
export function resolvePokerToken(
  option: string | undefined,
  env: Readonly<Record<string, string | undefined>>,
): string | null {
  return option?.trim() || env.KANBAI_POKER_TOKEN?.trim() || null;
}

/** The HTTP calls of one room. */
export interface PokerClient {
  readonly url: string;
  lobby(): Promise<Lobby>;
  state(token: string): Promise<RoomSnapshot>;
  details(token: string): Promise<DetailsState | null>;
  /** Who `token` seats: refused with `unknown-player` or `seat-expired`. */
  seat(token: string): Promise<SeatResponse>;
  join(body: { name: string; avatar?: string; ai: boolean }): Promise<string>;
  vote(token: string, body: { card: string; reason?: string; round: number }): Promise<void>;
  leave(token: string): Promise<void>;
}

export function createPokerClient(
  url: string,
  invite: string | null,
  fetchFn: typeof fetch,
): PokerClient {
  async function call(
    route: string,
    init: { method?: string; token?: string | undefined; body?: unknown } = {},
  ): Promise<{ body: unknown; headers: Headers }> {
    let response: Response;
    try {
      response = await fetchFn(`${url}${route}`, {
        method: init.method ?? 'GET',
        redirect: 'error',
        headers: {
          accept: 'application/json',
          'x-poker-request': '1',
          ...(init.body === undefined ? {} : { 'content-type': 'application/json' }),
          ...(init.token === undefined
            ? {}
            : { cookie: 'poker-seat=' + encodeURIComponent(init.token) }),
        },
        ...(init.body === undefined ? {} : { body: JSON.stringify(init.body) }),
        signal: AbortSignal.timeout(REQUEST_TIMEOUT_MS),
      });
    } catch (error) {
      const reason = error instanceof Error ? error.message : String(error);
      throw new CliError(
        EXIT_CODES.forge,
        'poker-unreachable',
        `The poker room does not answer on ${url} (${reason}). Check the URL and that the room runs.`,
        { url },
      );
    }
    const body: unknown = await response.json().catch(() => undefined);
    if (response.ok) return { body, headers: response.headers };
    const error = errorSchema.safeParse(body);
    if (!error.success || response.status >= 500) {
      throw new CliError(
        EXIT_CODES.forge,
        'poker-error',
        `The poker room answered ${String(response.status)}${error.success ? `: ${error.data.error.message}` : '.'}`,
        { url, status: response.status },
      );
    }
    const { code, message } = error.data.error;
    // A malformed request is the command line's fault; anything else the room refused.
    if (response.status === 400) throw new UsageError(code, message);
    refuse({ ok: false, code, message, details: { url } });
  }

  function parse<T>(schema: z.ZodType<T>, body: unknown): T {
    const result = schema.safeParse(body);
    if (!result.success) {
      throw new CliError(
        EXIT_CODES.forge,
        'poker-error',
        `${url} answered something that is not a KanbAI poker room.`,
        { url },
      );
    }
    return result.data;
  }

  return {
    url,
    lobby: async () => parse(lobbySchema, (await call('/api/state')).body),
    state: async (token) => {
      const { body } = await call('/api/state', { token });
      if (lobbySchema.safeParse(body).success)
        refuse({
          ok: false,
          code: 'not-seated',
          message: 'Join the room again.',
          details: { url },
        });
      return parse(snapshotSchema, body);
    },
    details: async (token) =>
      parse(detailsStateSchema, (await call('/api/details', { token })).body),
    seat: async (token) => parse(seatSchema, (await call('/api/seat', { token })).body),
    join: async (body) => {
      if (!invite)
        refuse({
          ok: false,
          code: 'invite-required',
          message: 'Use the full team link from the facilitator, including #invite=.',
          details: { url },
        });
      const response = await call('/api/join', { method: 'POST', body: { ...body, invite } });
      parse(joinSchema, response.body);
      const cookie = response.headers
        .getSetCookie()
        .find((value) => value.startsWith('poker-seat='));
      return parse(
        z.string().regex(/^[A-Za-z0-9_-]+$/),
        cookie?.split(';')[0]?.slice('poker-seat='.length),
      );
    },
    vote: async (token, body) => {
      await call('/api/vote', { method: 'POST', token, body });
    },
    leave: async (token) => {
      await call('/api/leave', { method: 'POST', token });
    },
  };
}

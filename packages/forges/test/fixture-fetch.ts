import { isDeepStrictEqual } from 'node:util';
import { z } from 'zod';

/*
 * A mocked `fetch` that answers from recorded HTTP interactions, so adapter tests never touch the
 * network. A request matches an interaction on its method, its URL and, when the interaction
 * gives one, its JSON body (for GraphQL: the operation name and the variables). A request without
 * a matching interaction gets HTTP 501, whose message names the request, so a test fails with a
 * readable error.
 */

const interactionSchema = z.strictObject({
  request: z.strictObject({
    method: z.enum(['GET', 'POST', 'PATCH', 'PUT', 'DELETE']),
    /** Relative to the base URL given to `fixtureFetch`, query string included. */
    path: z.string().startsWith('/'),
    /** Expected JSON body. Left out: any body matches. */
    body: z.unknown().optional(),
    /** For GraphQL requests: the operation name and the exact variables. */
    graphql: z
      .strictObject({ operation: z.string(), variables: z.record(z.string(), z.unknown()) })
      .optional(),
  }),
  response: z.strictObject({
    status: z.int(),
    headers: z.record(z.string(), z.string()).optional(),
    body: z.unknown().optional(),
    /** Raw text body, sent as is instead of `body` (GitLab raw files). */
    text: z.string().optional(),
  }),
  /** Answers one request only, then lets later interactions answer: the forge state changed. */
  once: z.boolean().optional(),
});

export type Interaction = z.input<typeof interactionSchema>;

const recordingSchema = z.strictObject({
  description: z.string(),
  interactions: z.array(interactionSchema),
});

/** Validates a recording (a fixture JSON file) and returns its interactions. */
export function interactionsOf(recording: unknown): Interaction[] {
  return recordingSchema.parse(recording).interactions;
}

/** A request the mocked `fetch` received. */
export interface RecordedRequest {
  readonly method: string;
  readonly url: string;
  readonly headers: Headers;
  readonly body: unknown;
}

export interface FixtureFetch {
  readonly fetch: (input: string, init: RequestInit) => Promise<Response>;
  /** Every request received, in order. */
  readonly requests: RecordedRequest[];
}

const GRAPHQL_OPERATION = /^\s*(?:query|mutation)\s+(\w+)/;

/**
 * A `fetch` serving `interactions`. Earlier interactions win, so a test can put its own in front
 * of a shared recording. Every interaction can answer any number of times, except those marked
 * `once`.
 */
export function fixtureFetch(
  interactions: readonly Interaction[],
  baseUrl = 'https://api.github.com',
): FixtureFetch {
  const requests: RecordedRequest[] = [];
  const spent = new Set<Interaction>();

  const matches = (interaction: Interaction, request: RecordedRequest): boolean => {
    const expected = interaction.request;
    if (expected.method !== request.method || `${baseUrl}${expected.path}` !== request.url) {
      return false;
    }
    if (expected.graphql !== undefined) {
      const sent = request.body as { query?: unknown; variables?: unknown } | null;
      const operation = GRAPHQL_OPERATION.exec(
        typeof sent?.query === 'string' ? sent.query : '',
      )?.[1];
      return (
        operation === expected.graphql.operation &&
        isDeepStrictEqual(sent?.variables, expected.graphql.variables)
      );
    }
    return !('body' in expected) || isDeepStrictEqual(request.body, expected.body);
  };

  return {
    requests,
    fetch(input, init) {
      const text = typeof init.body === 'string' ? init.body : null;
      const request: RecordedRequest = {
        method: init.method ?? 'GET',
        url: input,
        headers: new Headers(init.headers),
        body: text === null ? undefined : (JSON.parse(text) as unknown),
      };
      requests.push(request);
      const interaction = interactions.find(
        (candidate) => !spent.has(candidate) && matches(candidate, request),
      );
      if (!interaction) {
        const message = `No fixture for ${request.method} ${request.url} ${text ?? ''}`.trim();
        return Promise.resolve(Response.json({ message }, { status: 501 }));
      }
      if (interaction.once === true) spent.add(interaction);
      const { status, headers, body, text: raw } = interaction.response;
      const content = raw ?? (body === undefined ? null : JSON.stringify(body));
      const type =
        raw === undefined ? 'application/json; charset=utf-8' : 'text/plain; charset=utf-8';
      return Promise.resolve(
        new Response(content, { status, headers: { 'content-type': type, ...headers } }),
      );
    },
  };
}

/** A retry `sleep` that returns at once and records each wait in `waits`, in milliseconds. */
export function instantSleep(waits: number[]): (ms: number) => Promise<void> {
  return (ms) => {
    waits.push(ms);
    return Promise.resolve();
  };
}

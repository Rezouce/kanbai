/*
 * A `fetch` replacement that answers from recorded HTTP exchanges, so adapter tests never touch
 * the network. A request without a recorded answer fails the test.
 */
import { readFileSync } from 'node:fs';
import { isDeepStrictEqual } from 'node:util';

/** One recorded request and its response. */
export interface RecordedExchange {
  readonly method: string;
  /** Path below the API base, query excluded (`/projects/acme%2Fapi/issues`). */
  readonly path: string;
  /** Query parameters the request must carry. Other parameters are ignored. */
  readonly query?: Readonly<Record<string, string>>;
  /** JSON body the request must carry, compared deeply. Any body when left out. */
  readonly body?: unknown;
  /** Default 200. */
  readonly status?: number;
  readonly headers?: Readonly<Record<string, string>>;
  /** JSON response body. */
  readonly response?: unknown;
  /** Raw text response body, instead of `response`. */
  readonly text?: string;
  /** Answers one request only, then the next matching exchange answers: forge state changes. */
  readonly once?: boolean;
}

/** A request the adapter sent. */
export interface SentRequest {
  readonly method: string;
  readonly url: URL;
  readonly headers: Headers;
  readonly body: unknown;
}

export interface RecordedFetch {
  (input: string, init: RequestInit): Promise<Response>;
  /** Every request sent, in order. */
  readonly calls: SentRequest[];
}

/** Reads a fixture file of `test/fixtures` (`gitlab/contract-world.json`). */
export function loadFixture(name: string): RecordedExchange[] {
  const url = new URL(`./fixtures/${name}`, import.meta.url);
  return JSON.parse(readFileSync(url, 'utf8')) as RecordedExchange[];
}

/**
 * A fetch serving `exchanges` below `baseUrl`. When several exchanges match a request, the one
 * with the most query parameters wins, then the first one listed. An exchange marked `once` is
 * spent after its first answer.
 */
export function recordedFetch(
  baseUrl: string,
  exchanges: readonly RecordedExchange[],
): RecordedFetch {
  const calls: SentRequest[] = [];
  const used = new Set<RecordedExchange>();
  const base = new URL(baseUrl);

  const fetchLike = (input: string, init: RequestInit): Promise<Response> => {
    const url = new URL(input);
    const method = init.method ?? 'GET';
    const body: unknown = typeof init.body === 'string' ? JSON.parse(init.body) : undefined;
    calls.push({ method, url, headers: new Headers(init.headers), body });

    if (url.origin !== base.origin || !url.pathname.startsWith(base.pathname)) {
      return Promise.reject(new Error(`Unexpected request outside the API: ${method} ${input}`));
    }
    const path = url.pathname.slice(base.pathname.length);
    const candidates = exchanges.filter(
      (exchange) =>
        !used.has(exchange) &&
        exchange.method === method &&
        exchange.path === path &&
        Object.entries(exchange.query ?? {}).every(
          ([key, value]) => url.searchParams.get(key) === value,
        ) &&
        (exchange.body === undefined || isDeepStrictEqual(exchange.body, body)),
    );
    const size = (exchange: RecordedExchange): number => Object.keys(exchange.query ?? {}).length;
    const match = candidates.reduce<RecordedExchange | undefined>(
      (best, exchange) => (best === undefined || size(exchange) > size(best) ? exchange : best),
      undefined,
    );
    if (!match) {
      return Promise.reject(
        new Error(
          `No recorded exchange for ${method} ${path}${url.search}${body === undefined ? '' : ` ${JSON.stringify(body)}`}`,
        ),
      );
    }
    if (match.once === true) used.add(match);
    const text = match.text ?? (match.response === undefined ? '' : JSON.stringify(match.response));
    return Promise.resolve(
      new Response(text, {
        status: match.status ?? 200,
        headers: {
          'content-type': match.text === undefined ? 'application/json' : 'text/plain',
          ...match.headers,
        },
      }),
    );
  };
  return Object.assign(fetchLike, { calls });
}

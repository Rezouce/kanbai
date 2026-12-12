import {
  ForgeAuthError,
  ForgeError,
  ForgeNotFoundError,
  ForgePermissionError,
  ForgeRateLimitError,
  PRODUCT_NAME,
  type ForgeErrorContext,
} from '@kanbai/core';
import { z } from 'zod';
import { isIdempotentMethod, withRetries, type RetryOptions } from '../retry.js';

const validationFailureSchema = z.object({
  errors: z.array(z.object({ field: z.string().optional() })),
});

/**
 * Whether GitHub refused the request with HTTP 422 because of `field` (a validation error whose
 * `errors` name it).
 */
export function isInvalidField(error: unknown, field: string): boolean {
  if (!(error instanceof ForgeError) || error.status !== 422) return false;
  const parsed = validationFailureSchema.safeParse(error.cause);
  return parsed.success && parsed.data.errors.some((entry) => entry.field === field);
}

/** REST API version KanbAI is written against. */
export const GITHUB_API_VERSION = '2022-11-28';

/** The subset of the global `fetch` the adapter uses, so tests can replace it. */
export type FetchLike = (input: string, init: RequestInit) => Promise<Response>;

export interface GitHubHttpOptions {
  readonly host: string;
  readonly restBaseUrl: string;
  readonly graphqlUrl: string;
  readonly token: () => Promise<string>;
  readonly fetch: FetchLike;
  /** Retries of transient errors (rate limits, 502, 503). */
  readonly retry?: RetryOptions;
}

export interface RestRequest {
  readonly method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
  /** Path below the REST base, starting with `/`, query string included. */
  readonly path: string;
  readonly body?: unknown;
}

/** A REST response whose status was 2xx. */
interface OkResponse {
  readonly status: number;
  readonly headers: Headers;
  readonly json: unknown;
}

/** A GraphQL error as GitHub returns it (`type` is `NOT_FOUND`, `RATE_LIMITED`…). */
const graphqlErrorSchema = z.looseObject({
  type: z.string().optional(),
  message: z.string().optional(),
  path: z.array(z.union([z.string(), z.number()])).optional(),
});

export type GitHubGraphqlError = z.output<typeof graphqlErrorSchema>;

/** The `errors` of a GraphQL answer, when it has some. `data` is checked by the caller. */
const graphqlErrorsSchema = z.looseObject({
  errors: z.array(graphqlErrorSchema).optional(),
});

const GRAPHQL_MUTATION = /^\s*mutation\b/;

const NEXT_LINK = /<([^>]+)>\s*;\s*rel="next"/;

/** URL of the next page in a `Link` header, null on the last page. */
export function nextPageUrl(link: string | null): string | null {
  if (link === null) return null;
  for (const part of link.split(',')) {
    const match = NEXT_LINK.exec(part);
    if (match?.[1] !== undefined) return match[1];
  }
  return null;
}

/**
 * HTTP access to one GitHub host: authentication headers, error mapping, `Link` pagination and
 * GraphQL. Error messages never contain the token.
 */
export class GitHubHttp {
  readonly #options: GitHubHttpOptions;
  readonly #origin: string;

  constructor(options: GitHubHttpOptions) {
    this.#options = options;
    this.#origin = new URL(options.restBaseUrl).origin;
  }

  #context(status: number | null, cause?: unknown): ForgeErrorContext {
    return {
      forge: 'github',
      host: this.#options.host,
      status,
      ...(cause === undefined ? {} : { cause }),
    };
  }

  /** A `ForgeNotFoundError` for this host. */
  notFound(message: string): ForgeNotFoundError {
    return new ForgeNotFoundError(message, this.#context(404));
  }

  /** Sends a request, again while the answer is transient (see `withRetries`). */
  async #send(
    url: string,
    method: string,
    body: unknown,
    idempotent = isIdempotentMethod(method),
  ): Promise<Response> {
    return withRetries(
      () => this.#sendOnce(url, method, body),
      idempotent,
      ({ status, headers }) => ({
        // A 403 is a secondary limit only with these headers; any other 403 is a refusal.
        rateLimited:
          status === 429 ||
          (status === 403 &&
            (headers.has('retry-after') || headers.get('x-ratelimit-remaining') === '0')),
        retryAt: rateLimitReset(headers),
      }),
      this.#options.retry,
    );
  }

  async #sendOnce(url: string, method: string, body: unknown): Promise<Response> {
    const token = await this.#options.token();
    const headers: Record<string, string> = {
      Accept: 'application/vnd.github+json',
      Authorization: `Bearer ${token}`,
      'User-Agent': PRODUCT_NAME,
      'X-GitHub-Api-Version': GITHUB_API_VERSION,
    };
    const init: RequestInit = { method, headers };
    if (body !== undefined) {
      headers['Content-Type'] = 'application/json';
      init.body = JSON.stringify(body);
    }
    try {
      return await this.#options.fetch(url, init);
    } catch (error) {
      throw new ForgeError(
        `Cannot reach ${this.#options.host}: ${error instanceof Error ? error.message : String(error)}.`,
        this.#context(null, error),
      );
    }
  }

  async #readJson(response: Response): Promise<unknown> {
    const text = await response.text();
    if (text === '') return null;
    try {
      return JSON.parse(text) as unknown;
    } catch (error) {
      throw new ForgeError(
        `${this.#options.host} answered HTTP ${String(response.status)} with a body that is not JSON.`,
        this.#context(response.status, error),
      );
    }
  }

  /** Maps a non-2xx response to the matching `ForgeError`. */
  #errorOf(response: Response, json: unknown, what: string): ForgeError {
    const { status, headers } = response;
    const host = this.#options.host;
    const forgeMessage =
      typeof json === 'object' && json !== null && 'message' in json
        ? String(json.message)
        : `HTTP ${String(status)}`;
    const resetAt = rateLimitReset(headers);
    const rateLimited =
      status === 429 ||
      (status === 403 &&
        (headers.get('x-ratelimit-remaining') === '0' ||
          headers.has('retry-after') ||
          /rate limit/i.test(forgeMessage)));
    if (rateLimited) {
      return new ForgeRateLimitError(
        `The ${host} rate limit is reached${resetAt === null ? '' : ` until ${resetAt}`}. Try again later.`,
        { ...this.#context(status), resetAt },
      );
    }
    if (status === 401) {
      return new ForgeAuthError(
        `${host} refused the token (${forgeMessage}). Run: gh auth login --hostname ${host}`,
        this.#context(status),
      );
    }
    if (status === 403) {
      return new ForgePermissionError(
        `${host} refused access to ${what} (${forgeMessage}): your account lacks the permission for this action. If it should have it, check that your token has the repo scope: gh auth refresh --hostname ${host} --scopes repo`,
        this.#context(status),
      );
    }
    if (status === 404 || status === 410) {
      return new ForgeNotFoundError(`${what} not found on ${host}.`, this.#context(status));
    }
    // The body is kept as the cause: a 422 names the refused fields in `errors`.
    return new ForgeError(
      `${host} refused the request on ${what}: HTTP ${String(status)} (${forgeMessage}).`,
      this.#context(status, json ?? undefined),
    );
  }

  /**
   * Sends a REST request and returns the parsed body of a 2xx response. `what` names the target
   * in error messages (`Issue acme/api#12`).
   */
  async rest(request: RestRequest, what: string): Promise<OkResponse> {
    const url = `${this.#options.restBaseUrl}${request.path}`;
    const response = await this.#send(url, request.method ?? 'GET', request.body);
    const json = await this.#readJson(response);
    if (!response.ok) throw this.#errorOf(response, json, what);
    return { status: response.status, headers: response.headers, json };
  }

  /** Like `rest`, with the body checked by `schema`. */
  async restParsed<T>(request: RestRequest, what: string, schema: z.ZodType<T>): Promise<T> {
    const { json } = await this.rest(request, what);
    return this.parse(json, schema, what);
  }

  /** Every item of a paginated GET (`per_page=100`), following the `Link` header. */
  async restAll<T>(path: string, what: string, item: z.ZodType<T>): Promise<T[]> {
    const items: T[] = [];
    let url: string | null = `${this.#options.restBaseUrl}${path}`;
    while (url !== null) {
      const response = await this.#send(url, 'GET', undefined);
      const json = await this.#readJson(response);
      if (!response.ok) throw this.#errorOf(response, json, what);
      if (!Array.isArray(json)) {
        throw this.#invalid(what, 'expected a list');
      }
      for (const element of json) items.push(this.parse(element, item, what));
      url = nextPageUrl(response.headers.get('link'));
      // The token is only ever sent to the API host. Stopping there would return a partial list
      // as if it were complete, so the listing fails instead.
      if (url !== null && new URL(url).origin !== this.#origin) {
        throw new ForgeError(
          `${this.#options.host} pointed the next page of ${what} to another host (${new URL(url).origin}); KanbAI only sends the token to ${this.#origin}.`,
          this.#context(response.status),
        );
      }
    }
    return items;
  }

  /**
   * Runs a GraphQL query. GitHub answers HTTP 200 with `errors` for a missing repository or
   * issue (`NOT_FOUND`) and for a reached rate limit (`RATE_LIMITED`).
   */
  async graphql<T>(
    query: string,
    variables: Record<string, unknown>,
    what: string,
    schema: z.ZodType<T>,
  ): Promise<T> {
    // A query reads only, so it is as safe to send again as a GET.
    const response = await this.#send(
      this.#options.graphqlUrl,
      'POST',
      { query, variables },
      !GRAPHQL_MUTATION.test(query),
    );
    const json = await this.#readJson(response);
    if (!response.ok) throw this.#errorOf(response, json, what);
    const errors = this.parse(json, graphqlErrorsSchema, what).errors ?? [];
    const host = this.#options.host;
    if (errors.some((error) => error.type === 'RATE_LIMITED')) {
      const resetAt = rateLimitReset(response.headers);
      throw new ForgeRateLimitError(
        `The ${host} rate limit is reached${resetAt === null ? '' : ` until ${resetAt}`}. Try again later.`,
        { ...this.#context(response.status), resetAt },
      );
    }
    if (errors.some((error) => error.type === 'NOT_FOUND')) {
      throw new ForgeNotFoundError(`${what} not found on ${host}.`, this.#context(404));
    }
    if (errors.length > 0) {
      const messages = errors.map((error) => error.message ?? error.type ?? 'unknown error');
      throw new ForgeError(
        `${host} refused the GraphQL query on ${what}: ${messages.join('; ')}.`,
        this.#context(response.status),
      );
    }
    const data = typeof json === 'object' && json !== null && 'data' in json ? json.data : null;
    return this.parse(data, schema, what);
  }

  /**
   * Like `graphql`, but tolerates `NOT_FOUND` errors (for example a missing issue inside a valid
   * repository, or one missing repository inside a multi-repo batch) and returns `{ data, errors }`
   * after checking `RATE_LIMITED` and other GraphQL errors.
   */
  async graphqlPartial<T>(
    query: string,
    variables: Record<string, unknown>,
    what: string,
    schema: z.ZodType<T>,
  ): Promise<{ readonly data: T; readonly errors: readonly GitHubGraphqlError[] }> {
    const response = await this.#send(
      this.#options.graphqlUrl,
      'POST',
      { query, variables },
      !GRAPHQL_MUTATION.test(query),
    );
    const json = await this.#readJson(response);
    if (!response.ok) throw this.#errorOf(response, json, what);
    const errors = this.parse(json, graphqlErrorsSchema, what).errors ?? [];
    const host = this.#options.host;
    if (errors.some((error) => error.type === 'RATE_LIMITED')) {
      const resetAt = rateLimitReset(response.headers);
      throw new ForgeRateLimitError(
        `The ${host} rate limit is reached${resetAt === null ? '' : ` until ${resetAt}`}. Try again later.`,
        { ...this.#context(response.status), resetAt },
      );
    }
    const nonNotFound = errors.filter((error) => error.type !== 'NOT_FOUND');
    if (nonNotFound.length > 0) {
      const messages = nonNotFound.map((error) => error.message ?? error.type ?? 'unknown error');
      throw new ForgeError(
        `${host} refused the GraphQL query on ${what}: ${messages.join('; ')}.`,
        this.#context(response.status),
      );
    }
    const data = typeof json === 'object' && json !== null && 'data' in json ? json.data : null;
    return { data: this.parse(data, schema, what), errors };
  }

  #invalid(what: string, detail: string, cause?: unknown): ForgeError {
    return new ForgeError(
      `${this.#options.host} returned an unexpected response for ${what}: ${detail}.`,
      this.#context(null, cause),
    );
  }

  /** Validates a forge response. A mismatch is a `ForgeError`, never a crash further on. */
  parse<T>(value: unknown, schema: z.ZodType<T>, what: string): T {
    const result = schema.safeParse(value);
    if (!result.success) {
      const issue = result.error.issues[0];
      const where = issue === undefined ? '' : ` at ${issue.path.join('.') || '(root)'}`;
      throw this.#invalid(what, `${issue?.message ?? 'invalid'}${where}`, result.error);
    }
    return result.data;
  }
}

/**
 * Reset time of a rate limit, ISO 8601. `retry-after` (seconds from now) wins: GitHub sends it on
 * secondary limits, along with `x-ratelimit-*` headers that describe the primary hourly window.
 * `x-ratelimit-reset` (epoch seconds) counts only when the primary limit is spent
 * (`x-ratelimit-remaining: 0`). Null when neither applies.
 */
function rateLimitReset(headers: Headers): string | null {
  const retryAfter = Number(headers.get('retry-after') ?? Number.NaN);
  if (Number.isFinite(retryAfter) && retryAfter >= 0) {
    return new Date(Date.now() + retryAfter * 1000).toISOString();
  }
  const reset = Number(headers.get('x-ratelimit-reset') ?? Number.NaN);
  if (headers.get('x-ratelimit-remaining') === '0' && Number.isFinite(reset) && reset > 0) {
    return new Date(reset * 1000).toISOString();
  }
  return null;
}

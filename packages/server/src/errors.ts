import {
  ForgeAuthError,
  ForgeError,
  ForgeNotFoundError,
  ForgeRateLimitError,
  LabelCaseConflictError,
  SprintCloseIncompleteError,
  SprintStartIncompleteError,
  UserConfigError,
  type ForgeKind,
  type Refusal,
} from '@kanbai/core';
import { ForgeAuthError as TokenError } from '@kanbai/forges';
import { HTTPException } from 'hono/http-exception';
import type { ContentfulStatusCode } from 'hono/utils/http-status';

/** Body of every error response: `{ error: { code, message, details } }`. */
export interface ErrorBody {
  readonly error: {
    /** Stable, kebab-case. Business refusals keep the code of the service. */
    readonly code: string;
    /** English, actionable, shown as is to the user. Never contains a token. */
    readonly message: string;
    readonly details: unknown;
  };
}

/** An error response: the HTTP status, the body and extra headers. */
export interface ErrorResponse {
  readonly status: ContentfulStatusCode;
  readonly body: ErrorBody;
  readonly headers?: Readonly<Record<string, string>>;
}

/**
 * Refusals answered with 422: the request cannot be carried out as written (a forge kind missing
 * or wrong, a repository that does not exist or cannot be followed, a field the service refused).
 */
const UNPROCESSABLE_REFUSALS: ReadonlySet<string> = new Set([
  'forge-required',
  'forge-mismatch',
  'repo-not-found',
  'missing-rules',
  'invalid-rules',
  'invalid-repo-url',
  'invalid-title',
  'unknown-type',
  'dod-required',
  'invalid-story-points',
  'invalid-priority',
  'invalid-assignee',
  'reason-required',
  'empty-comment',
  'empty-selection',
  'invalid-selection',
  'task-unavailable',
  'missing-story-points',
  'invalid-entries',
  'ambiguous-repo',
]);

/** Refusals answered with 404: the task or sprint named in the URL does not exist. */
const NOT_FOUND_REFUSALS: ReadonlySet<string> = new Set(['task-not-found', 'sprint-not-found']);

/**
 * Status of a business refusal: 404 or 422 for the codes above, 409 for every other one (the
 * request conflicts with the current state: not followed, already blocked, assigned to someone
 * else).
 */
export function refusalStatus(code: string): 404 | 409 | 422 {
  if (NOT_FOUND_REFUSALS.has(code)) return 404;
  return UNPROCESSABLE_REFUSALS.has(code) ? 422 : 409;
}

/**
 * A business refusal of a service (`{ ok: false, code, message, details }`), thrown by a route so
 * that the error handler answers it with 404, 409 or 422 (`refusalStatus`).
 */
export class RefusalError extends Error {
  override readonly name = 'RefusalError';
  readonly refusal: Refusal<string, unknown>;

  constructor(refusal: Refusal<string, unknown>) {
    super(refusal.message);
    this.refusal = refusal;
  }
}

/** Throws the refusal as a `RefusalError`. */
export function refuse(refusal: Refusal<string, unknown>): never {
  throw new RefusalError(refusal);
}

/** One problem of a request that failed validation. */
export interface RequestIssue {
  /** Where: `json.title`, `query.priority.0`, `param.number`. */
  readonly path: string;
  readonly message: string;
}

/** A request whose params, query or body do not match the route schema. Answered with 400. */
export class RequestValidationError extends Error {
  override readonly name = 'RequestValidationError';
  readonly issues: readonly RequestIssue[];

  constructor(issues: readonly RequestIssue[]) {
    super(
      `Invalid request: ${issues.map((issue) => `${issue.path}: ${issue.message}`).join('; ')}.`,
    );
    this.issues = issues;
  }
}

/** Message of an unexpected error. The detail goes to the server log only. */
export const INTERNAL_ERROR_MESSAGE = 'Unexpected server error. The server log has the details.';

/** Command that logs the user in again on a forge host. */
export function loginCommand(forge: ForgeKind, host: string): string {
  return `${forge === 'github' ? 'gh' : 'glab'} auth login --hostname ${host}`;
}

/**
 * Maps an error to its response. `log` receives the detail of unexpected errors (500), with
 * anything that looks like a token redacted.
 */
export function errorResponse(error: unknown, log: (message: string) => void): ErrorResponse {
  if (error instanceof RefusalError) {
    const { code, message, details } = error.refusal;
    return { status: refusalStatus(code), body: errorBody(code, message, details) };
  }
  if (error instanceof RequestValidationError) {
    return {
      status: 400,
      body: errorBody('invalid-request', error.message, { issues: error.issues }),
    };
  }
  if (error instanceof LabelCaseConflictError) {
    return {
      status: 409,
      body: errorBody('label-case-conflict', error.message, {
        expected: error.expected,
        existing: error.existing,
      }),
    };
  }
  if (error instanceof ForgeAuthError) {
    const login = loginCommand(error.forge, error.host);
    return {
      status: 401,
      body: errorBody('forge-auth', error.message, { forge: error.forge, host: error.host, login }),
    };
  }
  if (error instanceof TokenError) {
    // No token could be read from `gh` / `glab`: the message names the command to run.
    // `login` only when logging in is the fix: not when the CLI is missing, too old or too slow.
    const { forge, host } = error;
    const target =
      forge === undefined || host === undefined
        ? {}
        : error.code === 'not-logged-in'
          ? { forge, host, login: loginCommand(forge, host) }
          : { forge, host };
    return {
      status: 401,
      body: errorBody('forge-auth', error.message, { ...target, reason: error.code }),
    };
  }
  if (error instanceof ForgeRateLimitError) {
    const retryAfter = secondsUntil(error.resetAt);
    return {
      status: 429,
      body: errorBody('forge-rate-limit', error.message, {
        forge: error.forge,
        host: error.host,
        resetAt: error.resetAt,
      }),
      ...(retryAfter === null ? {} : { headers: { 'Retry-After': String(retryAfter) } }),
    };
  }
  if (error instanceof ForgeNotFoundError) {
    return {
      status: 404,
      body: errorBody('forge-not-found', error.message, { forge: error.forge, host: error.host }),
    };
  }
  if (error instanceof SprintStartIncompleteError || error instanceof SprintCloseIncompleteError) {
    // What was written stays: the progress tells the UI what to report, repository by repository.
    const start = error instanceof SprintStartIncompleteError;
    return {
      status: 502,
      body: errorBody(
        start ? 'sprint-start-incomplete' : 'sprint-close-incomplete',
        error.message,
        {
          forge: error.forge,
          host: error.host,
          status: error.status,
          sprint: error.sprint,
          progress: error.progress,
        },
      ),
    };
  }
  if (error instanceof ForgeError) {
    // Forge error messages are written by the adapters, actionable and free of tokens.
    return {
      status: 502,
      body: errorBody('forge-error', error.message, {
        forge: error.forge,
        host: error.host,
        status: error.status,
      }),
    };
  }
  if (error instanceof UserConfigError) {
    return {
      status: 500,
      body: errorBody('invalid-config', error.message, { file: error.filePath }),
    };
  }
  if (error instanceof HTTPException) {
    return {
      status: error.status,
      body: errorBody('bad-request', error.message || 'Bad request.', null),
    };
  }
  log(`Unexpected error: ${redactSecrets(describe(error))}`);
  return { status: 500, body: errorBody('internal-error', INTERNAL_ERROR_MESSAGE, null) };
}

export function errorBody(code: string, message: string, details: unknown = null): ErrorBody {
  return { error: { code, message, details } };
}

function secondsUntil(time: string | null): number | null {
  if (time === null) return null;
  const ms = Date.parse(time) - Date.now();
  return Number.isNaN(ms) ? null : Math.max(0, Math.ceil(ms / 1000));
}

function describe(error: unknown): string {
  if (error instanceof Error) {
    return error.stack ?? `${error.name}: ${error.message}`;
  }
  return String(error);
}

/**
 * Token formats of GitHub (`ghp_…`, `gho_…`, `ghu_…`, `ghs_…`, `ghr_…`, `github_pat_…`) and GitLab
 * (`glpat-…` and the other `gl…-` prefixes), and `Bearer <token>` / `token <token>` headers.
 */
const SECRET_PATTERNS: readonly RegExp[] = [
  /\bgh[pousr]_[A-Za-z0-9]{20,}\b/g,
  /\bgithub_pat_[A-Za-z0-9_]{20,}\b/g,
  /\bgl[a-z]{2,8}-[A-Za-z0-9_-]{16,}\b/g,
  /\b(Bearer|token)\s+[A-Za-z0-9._~+/=-]{16,}/gi,
];

/** Replaces anything that looks like a forge token with `[redacted]`. */
export function redactSecrets(text: string): string {
  return SECRET_PATTERNS.reduce(
    (redacted, pattern) =>
      redacted.replace(pattern, (match: string, prefix?: string) =>
        typeof prefix === 'string' ? `${prefix} [redacted]` : '[redacted]',
      ),
    text,
  );
}

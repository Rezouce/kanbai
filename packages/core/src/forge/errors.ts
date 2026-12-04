import type { ForgeKind } from '../domain/types.js';

/** Where a forge error comes from. `status` is the HTTP status, null when there was no response. */
export interface ForgeErrorContext {
  readonly forge: ForgeKind;
  readonly host: string;
  readonly status: number | null;
  readonly cause?: unknown;
}

/**
 * Error returned by a forge, or raised while talking to it. Messages are in English, actionable,
 * and never contain a token.
 */
export class ForgeError extends Error {
  override readonly name: string = 'ForgeError';
  readonly forge: ForgeKind;
  readonly host: string;
  readonly status: number | null;

  constructor(message: string, context: ForgeErrorContext) {
    super(message, context.cause === undefined ? undefined : { cause: context.cause });
    this.forge = context.forge;
    this.host = context.host;
    this.status = context.status;
  }
}

/** The forge refused the token: missing, expired or invalid (HTTP 401). Logging in again fixes it. */
export class ForgeAuthError extends ForgeError {
  override readonly name: string = 'ForgeAuthError';
}

/**
 * The forge accepted the token but refused the action (HTTP 403 other than a rate limit): the
 * account lacks the permission (read-only access, GitLab reporter, locked issue), or the token
 * lacks a scope. Logging in again does not fix it.
 */
export class ForgePermissionError extends ForgeError {
  override readonly name: string = 'ForgePermissionError';
}

/** The repository, issue, comment or milestone does not exist, or the user cannot see it. */
export class ForgeNotFoundError extends ForgeError {
  override readonly name: string = 'ForgeNotFoundError';
}

/**
 * The assignee given to `createIssue` or `updateIssue` names no user the forge can assign: GitLab
 * has no user with that username (HTTP 404), GitHub refuses the login as an assignee of the
 * repository (HTTP 422). Nothing was written.
 */
export class ForgeUnknownAssigneeError extends ForgeError {
  override readonly name: string = 'ForgeUnknownAssigneeError';
  /** The login as it was given. */
  readonly login: string;

  constructor(login: string, message: string, context: ForgeErrorContext) {
    super(message, context);
    this.login = login;
  }
}

/** The forge rate limit is reached. `resetAt` is the ISO 8601 time it resets, null when unknown. */
export class ForgeRateLimitError extends ForgeError {
  override readonly name: string = 'ForgeRateLimitError';
  readonly resetAt: string | null;

  constructor(message: string, context: ForgeErrorContext & { readonly resetAt: string | null }) {
    super(message, context);
    this.resetAt = context.resetAt;
  }
}

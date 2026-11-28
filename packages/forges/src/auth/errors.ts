import type { ForgeKind } from '@kanbai/core';

/**
 * Why a token could not be obtained:
 * - `cli-missing`: `gh` / `glab` is not installed or not on the `PATH`;
 * - `not-logged-in`: the CLI has no token for the host;
 * - `timeout`: the CLI did not answer in time;
 * - `cli-failed`: the CLI failed for another reason.
 */
export type ForgeAuthErrorCode = 'cli-missing' | 'not-logged-in' | 'timeout' | 'cli-failed';

/**
 * Authentication error with an actionable message. The message never contains a token, and the
 * error carries no `cause`: the underlying `execFile` error holds the CLI output, which may.
 */
export class ForgeAuthError extends Error {
  override readonly name = 'ForgeAuthError';
  /** Forge and host the token was asked for. Set by `TokenProvider.getToken`. */
  readonly forge: ForgeKind | undefined;
  readonly host: string | undefined;

  constructor(
    readonly code: ForgeAuthErrorCode,
    message: string,
    target?: { readonly forge: ForgeKind; readonly host: string },
  ) {
    super(message);
    this.forge = target?.forge;
    this.host = target?.host;
  }
}

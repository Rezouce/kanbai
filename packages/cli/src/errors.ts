import { CommanderError } from 'commander';
import type { Refusal } from '@kanbai/core';
import { RefusalError, errorResponse, redactSecrets } from '@kanbai/server';
import type { CliErrorOutput } from './output.js';

/** Exit codes of every command. */
export const EXIT_CODES = {
  success: 0,
  /** A business refusal: the forge state or the rules do not allow it. */
  refusal: 1,
  /** The command line is wrong: unknown option, missing argument, bad reference, unreadable file. */
  usage: 2,
  /** The forge failed, refused the token, or something unexpected happened. */
  forge: 3,
} as const;

export type ExitCode = (typeof EXIT_CODES)[keyof typeof EXIT_CODES];

/** The command line cannot be carried out as written. Exit code 2. */
export class UsageError extends Error {
  override readonly name = 'UsageError';

  constructor(
    readonly code: string,
    message: string,
    readonly details: unknown = null,
  ) {
    super(message);
  }
}

/** Throws a service refusal, answered with exit code 1. */
export function refuse(refusal: Refusal<string, unknown>): never {
  throw new RefusalError(refusal);
}

/** Error codes that mean the forge or its authentication failed. */
const FORGE_CODES: ReadonlySet<string> = new Set([
  'forge-auth',
  'forge-rate-limit',
  'forge-not-found',
  'forge-error',
]);

export interface CliFailure {
  readonly exitCode: ExitCode;
  readonly output: CliErrorOutput;
}

/** Maps anything a command throws to its exit code and the error document. */
export function describeFailure(error: unknown): CliFailure {
  if (error instanceof UsageError) {
    return failure(EXIT_CODES.usage, error.code, error.message, error.details);
  }
  if (error instanceof CommanderError) {
    return failure(EXIT_CODES.usage, 'usage', error.message.replace(/^error: /, ''), null);
  }
  let unexpected: string | null = null;
  const { body } = errorResponse(error, (detail) => (unexpected = detail));
  const { code, details } = body.error;
  if (unexpected !== null) {
    // `errorResponse` writes a message meant for the server log; the CLI has no log.
    const message = error instanceof Error ? error.message : String(error);
    return failure(
      EXIT_CODES.forge,
      'internal-error',
      `Unexpected error: ${redactSecrets(message)}`,
      null,
    );
  }
  if (FORGE_CODES.has(code)) {
    return failure(EXIT_CODES.forge, code, body.error.message, details);
  }
  if (code === 'invalid-config') {
    return failure(EXIT_CODES.usage, code, body.error.message, details);
  }
  // Business refusals of the services, and label case conflicts.
  return failure(EXIT_CODES.refusal, code, body.error.message, details);
}

function failure(exitCode: ExitCode, code: string, message: string, details: unknown): CliFailure {
  return { exitCode, output: { error: { code, message, details } } };
}

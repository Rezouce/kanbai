/** Exit codes of the `kanbai` command (contract of tasks/201-cli-socle.md). */
export const ExitCode = {
  Success: 0,
  /** Business refusal: the tool answered `isError: true`. */
  Refused: 1,
  /** Usage error: missing or invalid argument, unreadable local file, Markdown that cannot be converted. */
  Usage: 2,
  /** Authentication (401), connection impossible, unexpected server response. */
  Server: 3,
} as const;

export type ExitCodeValue = (typeof ExitCode)[keyof typeof ExitCode];

/** Base class of the errors the CLI reports itself: the message goes to stderr, the code is the exit code. */
export abstract class CliError extends Error {
  abstract readonly exitCode: ExitCodeValue;

  constructor(message: string, options?: { cause?: unknown }) {
    super(message, options);
    this.name = new.target.name;
  }
}

/** Business refusal of a tool (`isError: true`); the message is the tool text, printed as is. Code 1. */
export class ToolError extends CliError {
  readonly exitCode = ExitCode.Refused;
}

/** Missing or invalid argument, unreadable local file, Markdown that cannot be converted. Code 2. */
export class UsageError extends CliError {
  readonly exitCode = ExitCode.Usage;
}

/** Body of every command that is registered but not implemented yet. Code 2. */
export class NotImplementedError extends UsageError {
  constructor() {
    super('Not implemented yet.');
  }
}

/** The server refused the token (HTTP 401). Code 3. */
export class AuthError extends CliError {
  readonly exitCode = ExitCode.Server;
}

/** Server unreachable, or unexpected response (HTTP error, protocol error, missing structured content). Code 3. */
export class ConnectionError extends CliError {
  readonly exitCode = ExitCode.Server;
}

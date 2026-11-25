import { UsageError } from './errors.js';

/**
 * Parses an ID argument or option (task, team, type, project, attachment): a positive integer
 * written in decimal digits only. Throws a UsageError (code 2) naming the argument otherwise.
 */
export function parseId(value: string, label: string): number {
  const trimmed = value.trim();
  if (!/^[0-9]+$/.test(trimmed)) {
    throw new UsageError(`${label} must be a positive integer, got "${value}".`);
  }
  const id = Number(trimmed);
  if (!Number.isSafeInteger(id) || id < 1) {
    throw new UsageError(`${label} must be a positive integer, got "${value}".`);
  }

  return id;
}

/** Commander option parser that accumulates a repeatable option (`--file a --file b`). */
export function collect(value: string, previous: string[] = []): string[] {
  return [...previous, value];
}

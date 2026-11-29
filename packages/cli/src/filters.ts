import { InvalidArgumentError, type Command } from 'commander';
import { PRIORITIES, type BacklogFilters, type RepoRef, type Status } from '@kanbai/core';
import { UsageError } from './errors.js';
import { resolveRepo } from './refs.js';
import { repoName } from './text.js';

/*
 * Task filters of `kanbai backlog` and `kanbai sprint show`, the filters of the backlog screen and
 * of the Kanban of the web UI.
 */

/** Statuses of open tasks: the backlog has no Done or Abandoned task. */
export const BACKLOG_STATUSES = ['todo', 'in-progress'] as const satisfies readonly Status[];

/** Repeatable option, comma-separated values allowed: `--type a --type b,c`. */
export function collect(value: string, previous: string[] | undefined): string[] {
  const values = value
    .split(',')
    .map((part) => part.trim())
    .filter((part) => part !== '');
  if (values.length === 0) {
    // An empty filter would match every task: `--repo "$REPO"` with REPO unset must not.
    throw new InvalidArgumentError('A value is required.');
  }
  return [...(previous ?? []), ...values];
}

/** The filter options a command was given. Each command declares only some of them. */
export interface TaskFilterOptions {
  readonly repo?: string[];
  readonly type?: string[];
  readonly untyped?: boolean;
  readonly priority?: string[];
  readonly status?: string[];
  readonly assignee?: string[];
  readonly unassigned?: boolean;
  readonly ready?: boolean;
  readonly blocked?: boolean;
  readonly needsAttention?: boolean;
}

/** `--repo`, `--type`, `--untyped`, `--assignee`, `--unassigned`: the filters of the Kanban. */
export function addKanbanFilterOptions(command: Command): Command {
  return command
    .option('--repo <repo>', 'repository path, host/path or URL (repeatable)', collect)
    .option('--type <key>', 'type key (repeatable)', collect)
    .option('--untyped', 'tasks without a type, besides the --type ones')
    .option('--assignee <login>', 'assignee login (repeatable)', collect)
    .option('--unassigned', 'tasks assigned to nobody, besides the --assignee ones');
}

/**
 * The service filters of the options given. `--untyped` and `--unassigned` add "none" to the
 * values of their filter, like the "No type" and "Unassigned" choices of the web UI. Repositories
 * are resolved like every other repository argument, so a typo or an unfollowed repository is
 * refused instead of filtering everything out.
 */
export function taskFilters(
  options: TaskFilterOptions,
  followed: readonly RepoRef[],
): BacklogFilters {
  const filters: {
    -readonly [K in keyof BacklogFilters]: BacklogFilters[K];
  } = {};
  if (options.repo !== undefined) {
    filters.repo = options.repo.map((input) => repoName(resolveRepo(input, followed)));
  }
  const types = [...(options.type ?? []), ...(options.untyped === true ? [null] : [])];
  if (types.length > 0) filters.type = types;
  if (options.priority !== undefined) {
    filters.priority = oneOf(options.priority, PRIORITIES, '--priority');
  }
  if (options.status !== undefined) {
    filters.status = oneOf(options.status, BACKLOG_STATUSES, '--status');
  }
  const assignees = [
    ...(options.assignee ?? []).map((login) => login.replace(/^@/, '')),
    ...(options.unassigned === true ? [null] : []),
  ];
  if (assignees.length > 0) filters.assignee = assignees;
  if (options.ready !== undefined) filters.ready = [options.ready];
  if (options.blocked !== undefined) filters.blocked = [options.blocked];
  if (options.needsAttention === true) filters.anomaliesOnly = true;
  return filters;
}

function oneOf<T extends string>(
  values: readonly string[],
  allowed: readonly T[],
  option: string,
): T[] {
  for (const value of values) {
    if (!(allowed as readonly string[]).includes(value)) {
      throw new UsageError(
        'usage',
        `${option} must be one of ${allowed.join(', ')}, not "${value}".`,
      );
    }
  }
  return values as T[];
}

import type { InferResponseType } from 'hono/client';
import { z } from 'zod';
import type { ApiClient } from '../../api.js';
import { parseDecimal } from '../../decimal.js';
import type { BacklogItem } from '../backlog/backlog.js';

type SprintsBody = InferResponseType<ApiClient['api']['sprints']['$get'], 200>;

/** A sprint of `GET /api/sprints`. */
export type Sprint = SprintsBody['sprints'][number];
/** `POST /api/sprints/preview`: the checks of a sprint start, nothing written. */
export type StartPreview = InferResponseType<ApiClient['api']['sprints']['preview']['$post'], 200>;
export type SelectionCheck = StartPreview['selections'][number];
export type StartWarning = StartPreview['warnings'][number];
const repoRefSchema = z.object({
  forge: z.enum(['github', 'gitlab']),
  host: z.string(),
  path: z.string(),
});

const startWarningSchema = z.discriminatedUnion('code', [
  z.object({
    code: z.literal('tasks-without-story-points'),
    tasks: z.array(z.object({ repo: repoRefSchema, number: z.number() })),
    message: z.string(),
  }),
  z.object({
    code: z.literal('capacity-deviation'),
    plannedSp: z.number(),
    averageSp: z.number(),
    deviation: z.number(),
    sprints: z.array(z.number()),
    message: z.string(),
  }),
]);

/**
 * `details.warnings` of a 409 `confirmation-required`: the warnings the start still needs
 * confirmed. Null when they cannot be read (an unknown code, a field missing), so that the error
 * message is shown instead.
 */
export function startWarningsOf(details: unknown): StartWarning[] | null {
  const parsed = z.object({ warnings: z.array(startWarningSchema) }).safeParse(details);
  return parsed.success ? parsed.data.warnings : null;
}

/** `GET /api/capacity`: Done SP of the last closed sprints. */
export type CapacityHistory = InferResponseType<ApiClient['api']['capacity']['$get'], 200>;
/** `POST /api/sprints`: what the start wrote in each repository. */
export type StartedSprint = InferResponseType<ApiClient['api']['sprints']['$post'], 201>;

/**
 * The sprint name, title of the milestones of sprint N: `Sprint <N>`, `Sprint <N> · <team>` for
 * the sprints of a team.
 */
export function sprintTitle(number: number, team: string | null = null): string {
  return team === null ? `Sprint ${String(number)}` : `Sprint ${String(number)} · ${team}`;
}

/**
 * Why a backlog task cannot be selected for a sprint, empty when it can, from what the server
 * says of it: it must be Ready (approvals aside: a task needs none to be planned), have the
 * estimate its type requires (`missingStoryPoints`), and not be in the open sprint of another
 * team. The server checks it again on preview.
 */
export function selectionBlockers(
  item: Pick<BacklogItem, 'ready' | 'readyReasons' | 'missingStoryPoints'> & {
    readonly otherSprint?: string | null;
  },
): string[] {
  const blockers: string[] = [];
  if (item.otherSprint != null) {
    blockers.push(
      `The task is in ${item.otherSprint}, a sprint of another team that is still open.`,
    );
  }
  if (!item.ready) {
    const reasons = item.readyReasons.filter((reason) => reason.code !== 'missing-approvals');
    if (item.readyReasons.length === 0) blockers.push('The task is not Ready for work.');
    blockers.push(...reasons.map((reason) => reason.message));
  }
  if (item.missingStoryPoints) {
    blockers.push('The task has no estimate, and its type requires story points.');
  }
  return blockers;
}

/**
 * Planned story points typed by the user: null when empty, a number when it reads as one (the
 * server refuses negative values and values above the estimate), `undefined` when it does not.
 */
export function parsePlanned(text: string): number | null | undefined {
  if (text.trim() === '') return null;
  return parseDecimal(text);
}

/** The task body of the sprint routes: `{ repo: { host, path }, number }`. */
export function taskBody(item: Pick<BacklogItem, 'repo' | 'number'>) {
  return { repo: { host: item.repo.host, path: item.repo.path }, number: item.number };
}

/** Same task, whatever the case of the host and path. */
export function sameTask(
  a: { readonly repo: { readonly host: string; readonly path: string }; readonly number: number },
  b: { readonly repo: { readonly host: string; readonly path: string }; readonly number: number },
): boolean {
  return (
    a.number === b.number &&
    a.repo.host.toLowerCase() === b.repo.host.toLowerCase() &&
    a.repo.path.toLowerCase() === b.repo.path.toLowerCase()
  );
}

/** Mean of the planned Done SP of the capacity history, null without a closed sprint. */
export function averageCapacity(history: CapacityHistory['sprints']): number | null {
  if (history.length === 0) return null;
  const sum = history.reduce((total, sprint) => total + sprint.plannedDoneSp, 0);
  return Math.round((sum / history.length) * 100) / 100;
}

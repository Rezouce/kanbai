import type { InferResponseType } from 'hono/client';
import type { ApiClient } from '../../api.js';
import type { BacklogItem } from '../backlog/backlog.js';

type SprintsBody = InferResponseType<ApiClient['api']['sprints']['$get'], 200>;

/** A sprint of `GET /api/sprints`. */
export type Sprint = SprintsBody['sprints'][number];
/** `POST /api/sprints/preview`: the checks of a sprint start, nothing written. */
export type StartPreview = InferResponseType<ApiClient['api']['sprints']['preview']['$post'], 200>;
export type SelectionCheck = StartPreview['selections'][number];
export type StartWarning = StartPreview['warnings'][number];
/** `GET /api/capacity`: Done SP of the last closed sprints. */
export type CapacityHistory = InferResponseType<ApiClient['api']['capacity']['$get'], 200>;
/** `POST /api/sprints`: what the start wrote in each repository. */
export type StartedSprint = InferResponseType<ApiClient['api']['sprints']['$post'], 201>;

/** Story points rule of a type: `required` or `optional`. */
export type StoryPointsRule = 'required' | 'optional';

/**
 * The active sprint of `GET /api/sprints` (highest number first): the highest number with an open
 * milestone, as the server reads it. Null when every sprint is closed.
 */
export function activeSprintOf(sprints: readonly Sprint[]): Sprint | null {
  return sprints.find((sprint) => sprint.state !== 'closed') ?? null;
}

/**
 * The sprint name, title of the milestones of sprint N: `Sprint <N>`, `Sprint <N> · <team>` for
 * the sprints of a team.
 */
export function sprintTitle(number: number, team: string | null = null): string {
  return team === null ? `Sprint ${String(number)}` : `Sprint ${String(number)} · ${team}`;
}

/**
 * Why a backlog task cannot be selected for a sprint, empty when it can: it must be Ready, have
 * an estimate when its type requires story points, and not be in the open sprint of another team.
 * The server checks it again on preview.
 */
export function selectionBlockers(
  item: Pick<BacklogItem, 'ready' | 'readyReasons' | 'type' | 'estimate'> & {
    readonly otherSprint?: string | null;
  },
  storyPoints: StoryPointsRule | undefined,
): string[] {
  const blockers: string[] = [];
  if (item.otherSprint != null) {
    blockers.push(
      `The task is in ${item.otherSprint}, a sprint of another team that is still open.`,
    );
  }
  if (!item.ready) {
    blockers.push(
      ...(item.readyReasons.length > 0
        ? item.readyReasons.map((reason) => reason.message)
        : ['The task is not Ready for work.']),
    );
  }
  // A known rule implies a known type.
  if (storyPoints === 'required' && item.estimate === null) {
    blockers.push(
      `The type ${item.type ?? '-'} requires story points, and the task has no estimate.`,
    );
  }
  return blockers;
}

/**
 * Planned story points typed by the user: null when empty, a number when it reads as one (the
 * server refuses negative values and values above the estimate), `undefined` when it does not.
 */
export function parsePlanned(text: string): number | null | undefined {
  const trimmed = text.trim();
  if (trimmed === '') return null;
  const value = Number(trimmed.replace(',', '.'));
  return Number.isFinite(value) ? value : undefined;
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

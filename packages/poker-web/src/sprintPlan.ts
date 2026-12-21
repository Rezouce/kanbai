import type { SprintBoard, SprintRow } from '@kanbai/poker-server/protocol';
import { otherSprintBlocker, selectionBlockers } from '@kanbai/sprint-planning';

export type PlanMode = 'start' | 'update';

const CLOSED = new Set(['done', 'abandoned']);

export function planMode(board: SprintBoard): PlanMode {
  return board.active === null ? 'start' : 'update';
}

/** Every task of the board: the active sprint's first, then the candidates, each in backlog order. */
export function boardRows(board: SprintBoard): SprintRow[] {
  return [...board.members, ...board.candidates];
}

/**
 * Why the task cannot join the sprint: a start takes only Ready tasks, as KanbAI's backlog does,
 * while a task added to an active sprint only has to be outside another team's sprint.
 */
export function blockersOf(row: SprintRow, mode: PlanMode): string[] {
  if (row.planned !== null) return [];
  if (mode === 'start') return selectionBlockers(row);
  return row.otherSprint === null ? [] : [otherSprintBlocker(row.otherSprint)];
}

/** A closed task stays in the sprint it was closed in: its report counts it. */
export function isLocked(row: SprintRow): boolean {
  return row.planned !== null && CLOSED.has(row.status);
}

/**
 * The tasks the plan starts with: the active sprint's, or for a start the tasks queued for the
 * next sprint that can join it, as KanbAI's sprint planning preselects them.
 */
export function initialPlan(board: SprintBoard): Set<string> {
  const mode = planMode(board);
  if (mode === 'update') return new Set(board.members.map((row) => row.ref));
  return new Set(
    board.candidates
      .filter((row) => row.nextSprint && blockersOf(row, mode).length === 0)
      .map((row) => row.ref),
  );
}

export function planChanges(
  board: SprintBoard,
  inSprint: ReadonlySet<string>,
): { add: SprintRow[]; remove: SprintRow[] } {
  return {
    add: board.candidates.filter((row) => inSprint.has(row.ref)),
    remove: board.members.filter((row) => !inSprint.has(row.ref)),
  };
}

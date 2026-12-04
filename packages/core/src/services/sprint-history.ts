/**
 * Reading of the sprint comments shared by the closing and the reports, so that both derive the
 * same start values. Internal: not exported from the package.
 */
import type {
  SprintAddedRecord,
  SprintClosingValues,
  SprintStartRecord,
} from '../domain/sprint-records.js';
import type { SprintTaskStatus } from '../domain/status.js';
import type { RepoRef, StoryPoints } from '../domain/types.js';
import type { ForgeMilestone } from '../forge/forge-client.js';
import { repoKey } from './repositories.js';
import { sprintMilestoneTitle } from './tasks-read.js';

const CLOSING_HEADER =
  /^\s*\*\*KanbAI · Sprint [1-9]\d*(?: · [a-z0-9]+(?:-[a-z0-9]+)*)? · closing\*\*/;

/** Whether the raw text of a corrupted sprint record is a closing comment. */
export function isClosingHeader(raw: string): boolean {
  return CLOSING_HEADER.test(raw);
}

/** Start values of a task in a sprint, as the closing writes them. */
export interface SprintStartValues {
  /** A start comment, no added comment, and no unreadable start or added comment. */
  readonly planned: boolean;
  /** `not-planned` for a Not planned task. */
  readonly statusAtStart: SprintTaskStatus;
  /**
   * The start comment's; for a Not planned task the added comment's, else the start comment's, and
   * the current estimate only without any of them. A recorded "no estimate" stays null.
   */
  readonly estimateAtStart: StoryPoints | null;
  /** The start comment's, null for a Not planned task. */
  readonly plannedSp: StoryPoints | null;
}

/**
 * Start values from the start and added comments of one sprint. `corrupted` when a start or
 * added comment of the sprint cannot be read: the task is then Not planned, whatever else it has.
 */
export function startValuesOf(
  start: SprintStartRecord | null,
  added: SprintAddedRecord | null,
  currentEstimate: StoryPoints | null,
  corrupted = false,
): SprintStartValues {
  if (start !== null && added === null && !corrupted) {
    return {
      planned: true,
      statusAtStart: start.statusAtStart,
      estimateAtStart: start.estimatedSp,
      plannedSp: start.plannedSp,
    };
  }
  return {
    planned: false,
    statusAtStart: 'not-planned',
    estimateAtStart:
      added !== null ? added.estimatedSp : start !== null ? start.estimatedSp : currentEstimate,
    plannedSp: null,
  };
}

/** The closing values of a record or summary row, without its other fields. */
export function closingValuesOf(values: SprintClosingValues): SprintClosingValues {
  return {
    statusAtStart: values.statusAtStart,
    statusAtEnd: values.statusAtEnd,
    estimatedSpAtStart: values.estimatedSpAtStart,
    plannedSp: values.plannedSp,
    doneSp: values.doneSp,
    remainingSp: values.remainingSp,
    revisedTotal: values.revisedTotal,
  };
}

/** The milestone of sprint N of `team` in `repo`, in milestones read by `repoKey`. */
export function findSprintMilestone(
  milestones: ReadonlyMap<string, readonly ForgeMilestone[]>,
  repo: RepoRef,
  sprint: number,
  team: string | null,
): ForgeMilestone | undefined {
  const title = sprintMilestoneTitle(sprint, team);
  return milestones.get(repoKey(repo))?.find((milestone) => milestone.title === title);
}

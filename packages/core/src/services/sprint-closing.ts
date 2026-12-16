/**
 * Sprint closing: the closing comments, the milestone summaries, and the check that both copies
 * of the sprint history still agree. The checks of what the user enters are in
 * `sprint-closing-checks.ts`. See `docs/forge-conventions.md`, "Sprints" and "Generated comments".
 */
import {
  formatClosingComment,
  formatMilestoneDescription,
  inSprint,
  parseMilestoneDescription,
  type MilestoneSummaryRow,
  type SprintClosingRecord,
  type SprintClosingValues,
  type SprintId,
} from '../domain/sprint-records.js';
import type { SprintTaskStatus } from '../domain/status.js';
import { SP_TOLERANCE } from '../domain/story-points.js';
import { deriveTask } from '../domain/task.js';
import { roundHours } from '../domain/time-tracking.js';
import type { IssueSnapshot, RepoRef, Status, StoryPoints, TaskRef } from '../domain/types.js';
import { ForgeError, ForgeNotFoundError } from '../forge/errors.js';
import type { ForgeClient, ForgeComment, ForgeMilestone } from '../forge/forge-client.js';
import { isStoryPointsLabel, nextSprintLabel, storyPointsLabel } from '../domain/labels.js';
import {
  formatEstimateCarriedOverComment,
  parseTaskEventComment,
} from '../domain/sprint-records.js';
import {
  ensureNextSprintLabel,
  ensureStoryPointsLabel,
  LabelCaseConflictError,
  existingLabelName,
} from './labels.js';
import {
  describeRepo,
  errorMessage,
  readStatusEvents,
  refusal,
  sameRepo,
  type Refusal,
  type RepoWarning,
  withLateIssues,
} from './common.js';
import {
  checkEntries,
  checkHours,
  closeRefusal,
  closingRecord,
  sprintMismatch,
  type ClosingViolation,
  type SprintMismatchRefusal,
} from './sprint-closing-checks.js';
import {
  closingValuesOf,
  findSprintMilestone,
  sprintRecordsOf,
  startValuesOf,
} from './sprint-history.js';
import {
  computeSprintTime,
  sprintStartOf,
  type SprintTimeInput,
  type SprintTimeTask,
} from './sprint-time.js';
import {
  findSprint,
  sprintMilestoneTitle,
  type ClosingSprintsRead,
  type Sprint,
  type SprintContext,
  type SprintNotFoundRefusal,
  type SprintWarning,
} from './sprint-model.js';

// ---------------------------------------------------------------------------------------------
// Carry-over

/**
 * After the closing comment of a task that is still open and not Done, its estimate becomes its
 * Remaining SP. The `KanbAI · Estimate carried over` comment goes first: it marks the
 * carry-over as begun. Then the `sp:*` label is replaced (created when the repository
 * lacks it). A resumed closing that finds the comment of this sprint only writes a label still
 * missing, and nothing once the estimate changed since the comment (someone re-estimated by
 * hand). Nothing is written when the estimate is already the Remaining SP. True when a label was
 * written. `issue` is the open issue, read after its closing comment. `onIssueWrite` is called
 * after the comment and after the removal of old labels, so that a carry-over cut short by a
 * later failure is still reported.
 */
async function carryRemaining(
  client: ForgeClient,
  repoPath: string,
  sprint: number,
  team: string | null,
  task: SprintClosingTask,
  issue: IssueSnapshot,
  values: SprintClosingValues,
  onIssueWrite: () => void,
): Promise<boolean> {
  if (!(values.remainingSp > SP_TOLERANCE)) return false;
  const wanted = storyPointsLabel(values.remainingSp);
  const stale = issue.labels.filter((name) => isStoryPointsLabel(name) && name !== wanted);
  const missing = !issue.labels.includes(wanted);
  if (stale.length === 0 && !missing) return false;

  const comments = await client.listComments(repoPath, task.ref.number);
  const begun = comments.find((comment) => {
    const record = parseTaskEventComment(comment.body);
    return record?.kind === 'estimate-carried-over' && inSprint(record, sprint, team);
  });
  if (begun !== undefined) {
    // A resumed closing: the estimate changed by hand since the comment wins.
    const since = Date.parse(begun.createdAt);
    const events = await client.listLabelEvents(repoPath, task.ref.number);
    // Our own removal of the old label is no change; another estimate added, or ours removed, is.
    const changed = events.some(
      (event) =>
        isStoryPointsLabel(event.label) &&
        Date.parse(event.createdAt) >= since &&
        (event.action === 'added') !== (event.label === wanted),
    );
    if (changed) return false;
  } else {
    await client.createComment(
      repoPath,
      task.ref.number,
      formatEstimateCarriedOverComment({
        sprint,
        team,
        estimate: values.remainingSp,
        previous: deriveTask(issue, []).estimate,
      }),
    );
    onIssueWrite();
  }
  const label = await ensureStoryPointsLabel(client, repoPath, values.remainingSp);
  if (stale.length > 0) {
    await client.removeLabels(repoPath, task.ref.number, stale);
    onIssueWrite();
  }
  if (missing) await client.addLabels(repoPath, task.ref.number, [label]);
  return true;
}

/** Whether a task ends the sprint unfinished: neither Done nor Abandoned. */
function unfinished(values: SprintClosingValues): boolean {
  return values.statusAtEnd !== 'done' && values.statusAtEnd !== 'abandoned';
}

/**
 * After the closing comment of a task that is still open and not Done, it is queued for the next
 * sprint: the next sprint label of the team is added. `labelReady` makes sure the repository has
 * the label, once per repository, and is false when GitHub has it under another case
 * (`Next-Sprint`, which `prepareClosing` warns about): the closing then goes on without queueing.
 * True when the label was added; nothing is written when the task already has it.
 */
async function queueForNextSprint(
  client: ForgeClient,
  repoPath: string,
  team: string | null,
  issue: IssueSnapshot,
  labelReady: () => Promise<boolean>,
): Promise<boolean> {
  const label = nextSprintLabel(team);
  if (issue.labels.includes(label)) return false;
  if (!(await labelReady())) return false;
  await client.addLabels(repoPath, issue.number, [label]);
  return true;
}

/**
 * The next sprint label as a repository has it under another case on GitHub (`Next-Sprint`),
 * null when it has the exact label or none.
 */
async function nextSprintLabelConflict(
  client: ForgeClient,
  repoPath: string,
  team: string | null,
): Promise<string | null> {
  const label = nextSprintLabel(team);
  const existing = await existingLabelName(client, repoPath, label);
  return existing === label ? null : existing;
}

// ---------------------------------------------------------------------------------------------
// Types

/** A task of the active sprint, as the closing form shows it. */
export interface SprintClosingTask {
  readonly ref: TaskRef;
  readonly title: string;
  readonly webUrl: string;
  /** Login of the assignee, null when there is none. */
  readonly assignee: string | null;
  /** Status now: the status at end the closing writes. */
  readonly status: Status;
  /** Current estimate. */
  readonly estimate: StoryPoints | null;
  /** From the start comment; for a Not planned task, from the added comment, else the current estimate. */
  readonly estimateAtStart: StoryPoints | null;
  /** From the start comment, null for a Not planned task. */
  readonly plannedSp: StoryPoints | null;
  /** False without a start comment, or with an added comment. */
  readonly planned: boolean;
  /** `not-planned` for a Not planned task. */
  readonly statusAtStart: SprintTaskStatus;
  /**
   * Closing comment already posted by an interrupted closing. The task keeps it: it needs no
   * entry, and an entry given for it is ignored.
   */
  readonly closing: SprintClosingRecord | null;
  /** A start or added comment of this sprint has an intact header but cannot be read. */
  readonly corruptedRecords: boolean;
}

/** Working hours tracked during the sprint, up to now, for the closing to confirm or correct. */
export interface SprintClosingTime {
  /** Every task of the sprint, tracked or not, in closing order. */
  readonly tasks: readonly SprintTimeTask[];
}

export interface SprintClosingPreparation {
  readonly ok: true;
  readonly sprint: number;
  /** Team of the sprint: the user's, null when they have none. */
  readonly team: string | null;
  readonly startedOn: string | null;
  /** In configuration order of the repositories, then by issue number. */
  readonly tasks: readonly SprintClosingTask[];
  readonly time: SprintClosingTime;
  readonly warnings: readonly SprintWarning[];
}

export type NoActiveSprintRefusal = Refusal<'no-active-sprint', Record<string, never>>;

export type PrepareClosingResult = SprintClosingPreparation | NoActiveSprintRefusal;

/** What the user enters for one task. */
export interface SprintClosingEntry {
  readonly ref: TaskRef;
  readonly doneSp: StoryPoints | null;
  readonly remainingSp: StoryPoints | null;
  readonly comment?: string | null;
}

/** Hours spent on a task during the sprint, corrected at closing (a pause forgotten). */
export interface TaskHoursEntry {
  readonly ref: TaskRef;
  readonly hours: number;
}

export interface SprintCloseRequest {
  readonly entries: readonly SprintClosingEntry[];
  /**
   * Hours spent on tasks of the sprint, replacing the hours tracked. A task without entry keeps
   * the hours tracked.
   */
  readonly hours?: readonly TaskHoursEntry[];
  /** The sprint the entries were made for. Refused when another sprint is active. */
  readonly sprint?: number;
  /**
   * Closes even though tasks have a sprint comment that cannot be read (`corruptedRecords`):
   * their start values are then unknown and written as Not planned. Without it, such tasks are
   * refused with `corrupted-records`, so that the user repairs the comment on the forge first.
   */
  readonly acceptCorruptedRecords?: true;
}

/** Why an entry, or a task without one, prevents the closing. */
export type ClosingCheckViolation =
  | ClosingViolation
  | { readonly code: 'not-in-sprint'; readonly message: string }
  | { readonly code: 'duplicate'; readonly message: string }
  | { readonly code: 'missing-entry'; readonly message: string }
  | { readonly code: 'corrupted-records'; readonly message: string };

export interface ClosingCheck {
  readonly ref: TaskRef;
  /** Null when the entry names a task that is not in the sprint. */
  readonly task: SprintClosingTask | null;
  /** Null for a sprint task without entry. */
  readonly entry: SprintClosingEntry | null;
  readonly violations: readonly ClosingCheckViolation[];
  /**
   * Done + Remaining as the closing would write it (Remaining 0 for a Done task, both 0 for an Abandoned one), or the value of
   * a closing comment already posted. Null when the entry is missing or its story points are
   * refused.
   */
  readonly revisedTotal: StoryPoints | null;
}

/** Why the hours of a task are refused. */
export interface HoursViolation {
  readonly code: 'hours-invalid' | 'hours-not-in-sprint' | 'hours-duplicate';
  readonly message: string;
}

/** The check of one hours entry. */
export interface HoursCheck {
  readonly ref: TaskRef;
  readonly hours: number;
  readonly violations: readonly HoursViolation[];
}

/** The checks of a closing request, without writing anything. */
export interface SprintClosingValidation {
  readonly ok: true;
  readonly sprint: number;
  /** Entries for tasks outside the sprint first, then every sprint task in closing order. */
  readonly checks: readonly ClosingCheck[];
  /** One per hours entry, in request order. */
  readonly hoursChecks: readonly HoursCheck[];
  /** No check has a violation: `close` succeeds with these entries. */
  readonly canClose: boolean;
}

export type ValidateClosingResult =
  SprintClosingValidation | NoActiveSprintRefusal | SprintMismatchRefusal;

export type SprintCloseRefusal =
  | NoActiveSprintRefusal
  | SprintMismatchRefusal
  | Refusal<'invalid-entries', { readonly checks: readonly ClosingCheck[] }>
  | Refusal<'invalid-hours', { readonly checks: readonly HoursCheck[] }>;

/** What the closing wrote in one repository. */
export interface RepoCloseProgress {
  readonly repo: RepoRef;
  /** Issues that got their closing comment from this call. */
  readonly commented: readonly number[];
  /** Open issues not Done whose estimate became their Remaining SP in this call. */
  readonly reestimated: readonly number[];
  /**
   * Open issues not Done whose carry-over this call began (comment posted or old `sp:*` label
   * removed) without finishing it. Close again to finish.
   */
  readonly partlyReestimated: readonly number[];
  /** Open issues not Done queued for the next sprint by this call (next sprint label added). */
  readonly carriedOver: readonly number[];
  /** The milestone got its summary, due date and closed state. */
  readonly milestoneClosed: boolean;
  readonly complete: boolean;
}

export type SprintCloseResult =
  | {
      readonly ok: true;
      readonly sprint: number;
      readonly closedOn: string;
      readonly repos: readonly RepoCloseProgress[];
    }
  | SprintCloseRefusal;

/**
 * The closing stopped on a forge error. What was written stays; `progress` tells what. Close
 * again: closing comments already posted are kept and the rest is written.
 */
export class SprintCloseIncompleteError extends ForgeError {
  override readonly name: string = 'SprintCloseIncompleteError';
  readonly sprint: number;
  readonly progress: readonly RepoCloseProgress[];

  constructor(
    sprint: number,
    progress: readonly RepoCloseProgress[],
    failedRepo: RepoRef,
    cause: unknown,
  ) {
    const reason = errorMessage(cause);
    const done = progress
      .filter(
        (entry) =>
          entry.milestoneClosed ||
          entry.commented.length > 0 ||
          entry.reestimated.length > 0 ||
          entry.partlyReestimated.length > 0 ||
          entry.carriedOver.length > 0,
      )
      .map((entry) => {
        const parts = [`${String(entry.commented.length)} commented`];
        if (entry.reestimated.length > 0) {
          parts.push(`${String(entry.reestimated.length)} re-estimated`);
        }
        if (entry.partlyReestimated.length > 0) {
          parts.push(`${String(entry.partlyReestimated.length)} partly re-estimated`);
        }
        if (entry.carriedOver.length > 0) {
          parts.push(`${String(entry.carriedOver.length)} carried over to the next sprint`);
        }
        if (entry.milestoneClosed) parts.push('milestone closed');
        return `${describeRepo(entry.repo)}: ${parts.join(', ')}`;
      });
    super(
      `Sprint ${String(sprint)} was only partly closed: ${describeRepo(failedRepo)} failed (${reason}). ` +
        `Done so far: ${done.length === 0 ? 'nothing' : done.join('; ')}. ` +
        'Nothing was rolled back. Close again to finish: closing comments already posted are kept.',
      cause instanceof ForgeError
        ? { forge: cause.forge, host: cause.host, status: cause.status, cause }
        : { forge: failedRepo.forge, host: failedRepo.host, status: null, cause },
    );
    this.sprint = sprint;
    this.progress = progress;
  }
}

/** A disagreement between the closing comments and the milestone summaries of a sprint. */
export type SprintMismatch =
  | {
      /** The milestone is closed but its description has no summary. */
      readonly code: 'missing-summary';
      readonly repo: RepoRef;
      readonly message: string;
    }
  | {
      /** The summary header is intact but its table cannot be read. */
      readonly code: 'corrupted-summary';
      readonly repo: RepoRef;
      readonly message: string;
    }
  | {
      /** The summary has a row for the task but the task has no closing comment. */
      readonly code: 'missing-comment';
      readonly task: TaskRef;
      readonly row: MilestoneSummaryRow;
      readonly message: string;
    }
  | {
      /** The closing comment header is intact but its content cannot be read. */
      readonly code: 'corrupted-comment';
      readonly task: TaskRef;
      readonly message: string;
    }
  | {
      /** The task has a closing comment but no row in the summary. */
      readonly code: 'missing-row';
      readonly task: TaskRef;
      readonly comment: SprintClosingRecord;
      readonly message: string;
    }
  | {
      readonly code: 'differing-values';
      readonly task: TaskRef;
      /** Fields of `SprintClosingValues` (and `planned`) that differ. */
      readonly fields: readonly string[];
      readonly comment: SprintClosingRecord;
      readonly row: MilestoneSummaryRow;
      readonly message: string;
    };

export type SprintMismatchCode = SprintMismatch['code'];

export type CheckConsistencyResult =
  | {
      readonly ok: true;
      readonly sprint: number;
      /** Team of the sprint: the user's, null when they have none. */
      readonly team: string | null;
      readonly mismatches: readonly SprintMismatch[];
      /** Repositories that could not be read. Their mismatches are missing. */
      readonly repoWarnings: readonly RepoWarning[];
    }
  | SprintNotFoundRefusal;

// ---------------------------------------------------------------------------------------------
// Service part

export interface SprintClosingContext extends SprintContext {
  /**
   * Issues KanbAI just attached to the milestone of `sprint` in `repo`, which the forge may not
   * list yet (`TaskReadService.attachedLately`).
   */
  readonly attachedLately: (repo: RepoRef, sprint: SprintId) => readonly number[];
  /** Drops the cached reads of a repository after a write. */
  readonly invalidate: (repo: RepoRef) => void;
}

export interface SprintClosing {
  prepareClosing(): Promise<PrepareClosingResult>;
  /** The checks `close` makes on `request`, with the revised totals. Writes nothing. */
  validateClosing(request: SprintCloseRequest): Promise<ValidateClosingResult>;
  close(request: SprintCloseRequest): Promise<SprintCloseResult>;
  checkConsistency(sprint: number): Promise<CheckConsistencyResult>;
}

interface Prepared {
  readonly sprint: Sprint;
  readonly warnings: readonly SprintWarning[];
  readonly milestones: ReadonlyMap<string, readonly ForgeMilestone[]>;
  readonly tasks: readonly SprintClosingTask[];
  readonly timeInputs: readonly SprintTimeInput[];
}

export function createSprintClosing(context: SprintClosingContext): SprintClosing {
  const { clientOf, limit } = context;

  const prepare = async (): Promise<Prepared | null> => {
    const read = await context.readAllSprints();
    const sprint = read.sprints.find((candidate) => candidate.state !== 'closed');
    if (sprint === undefined) return null;
    const title = sprintMilestoneTitle(sprint.number, sprint.team);
    const perRepo = await Promise.all(
      sprint.repos.map(async ({ repo }) => {
        const client = clientOf(repo);
        const listed = await client.listIssuesByMilestone(repo.path, title);
        const hinted = context.attachedLately(repo, { sprint: sprint.number, team: sprint.team });
        const issues = await withLateIssues(
          client,
          repo.path,
          listed,
          hinted,
          limit,
          (issue) => issue.milestone === title,
        );
        return Promise.all(
          issues.map((issue) =>
            limit(async () => {
              const [comments, statusEvents] = await Promise.all([
                client.listComments(repo.path, issue.number),
                readStatusEvents(client, repo.path, issue),
              ]);
              const task = closingTask(
                repo,
                issue,
                { sprint: sprint.number, team: sprint.team },
                comments,
              );
              const input: SprintTimeInput = {
                ref: task.ref,
                issue,
                comments,
                statusEvents,
              };
              return { input, task };
            }),
          ),
        );
      }),
    );
    const entries = perRepo.flat();
    return {
      sprint,
      warnings: read.warnings,
      milestones: read.milestones,
      tasks: entries.map((entry) => entry.task),
      timeInputs: entries.map((entry) => entry.input),
    };
  };

  const prepareTime = async ({
    sprint,
    milestones,
    tasks,
    timeInputs: inputs,
  }: Prepared): Promise<SprintTimeTask[]> => {
    const confirmedHours = new Map(tasks.map((task) => [task.ref, task.closing?.trackedHours]));
    const confirmedTime = sprint.repos.flatMap(({ repo, state }) => {
      if (state !== 'closed') return [];
      const milestone = findSprintMilestone(milestones, repo, sprint.number, sprint.team);
      if (milestone === undefined) return [];
      const time = parseMilestoneDescription(milestone.description).time;
      return time?.kind === 'time' && inSprint(time, sprint.number, sprint.team)
        ? [{ repo, tasks: time.tasks }]
        : [];
    });
    const timeIn = (repo: RepoRef) => confirmedTime.find((item) => sameRepo(item.repo, repo));
    const liveTime = await computeSprintTime(
      sprint.number,
      sprint.team,
      inputs.filter(
        ({ ref }) => timeIn(ref.repo) === undefined && confirmedHours.get(ref) === undefined,
      ),
      sprintStartOf(inputs, sprint.number, sprint.team, sprint.startedOn, context.timeZone),
      { clientOf, limit, now: context.now(), timeZone: context.timeZone },
    );
    const liveByRef = new Map(liveTime.map((item) => [item.ref, item]));
    return inputs.map(({ ref, issue }) => {
      const live = liveByRef.get(ref);
      if (live !== undefined) return live;
      const saved = timeIn(ref.repo)?.tasks.find((item) => item.issue === ref.number);
      const facts = deriveTask(issue, []);
      return {
        ref,
        title: issue.title,
        type: saved === undefined ? facts.type : saved.type,
        assignee: saved === undefined ? (facts.assignee?.login ?? null) : saved.assignee,
        trackedHours: confirmedHours.get(ref) ?? saved?.trackedHours ?? 0,
      };
    });
  };

  /** A warning per repository whose next sprint label GitHub has under another case. */
  const labelWarnings = async (prepared: Prepared): Promise<SprintWarning[]> => {
    const { sprint } = prepared;
    const label = nextSprintLabel(sprint.team);
    const found = await Promise.all(
      sprint.repos.map(async ({ repo }) => ({
        repo,
        existing: await nextSprintLabelConflict(clientOf(repo), repo.path, sprint.team),
      })),
    );
    return found.flatMap(({ repo, existing }) =>
      existing === null
        ? []
        : [
            {
              code: 'next-sprint-label-conflict' as const,
              repo,
              label,
              existing,
              message: `${describeRepo(repo)} has the label "${existing}" instead of "${label}": the closing cannot queue its unfinished tasks for the next sprint. Rename the label on the forge first.`,
            },
          ],
    );
  };

  /**
   * Writes the closing in one repository: the closing comments still missing, the carry-over of
   * the Remaining SP and to the next sprint, then the milestone summary, due date and closed state.
   */
  const closeInRepo = async (
    entry: MutableRepoCloseProgress,
    prepared: Prepared,
    entryOf: ReadonlyMap<SprintClosingTask, SprintClosingEntry>,
    hoursByRef: ReadonlyMap<TaskRef, number>,
    timeTasks: readonly SprintTimeTask[],
    closedOn: string,
  ): Promise<void> => {
    const { sprint } = prepared;
    const { repo } = entry;
    const client = clientOf(repo);
    const tasks = prepared.tasks.filter((task) => sameRepo(task.ref.repo, repo));
    const rows: MilestoneSummaryRow[] = [];
    let labelReady: Promise<boolean> | undefined;
    const nextLabelReady = (): Promise<boolean> =>
      (labelReady ??= ensureNextSprintLabel(client, repo.path, sprint.team).then(
        () => true,
        (error: unknown) => {
          if (error instanceof LabelCaseConflictError) return false;
          throw error;
        },
      ));
    for (const task of tasks) {
      let values: SprintClosingValues;
      if (task.closing !== null) {
        values = task.closing;
      } else {
        const given = entryOf.get(task);
        if (given === undefined) continue; // Unreachable: checked by `close`.
        const record = closingRecord(
          { sprint: sprint.number, team: sprint.team },
          task,
          given,
          hoursByRef.get(task.ref) ?? 0,
        );
        await client.createComment(repo.path, task.ref.number, formatClosingComment(record));
        entry.commented.push(task.ref.number);
        values = record;
      }
      const issue = unfinished(values) ? await client.getIssue(repo.path, task.ref.number) : null;
      if (issue?.state === 'open') {
        if (
          await carryRemaining(
            client,
            repo.path,
            sprint.number,
            sprint.team,
            task,
            issue,
            values,
            () => {
              // Left there when a later write of the carry-over fails.
              if (!entry.partlyReestimated.includes(task.ref.number)) {
                entry.partlyReestimated.push(task.ref.number);
              }
            },
          )
        ) {
          entry.partlyReestimated = entry.partlyReestimated.filter(
            (number) => number !== task.ref.number,
          );
          entry.reestimated.push(task.ref.number);
        }
        if (await queueForNextSprint(client, repo.path, sprint.team, issue, nextLabelReady)) {
          entry.carriedOver.push(task.ref.number);
        }
      }
      rows.push({
        issue: task.ref.number,
        title: task.title,
        planned: values.statusAtStart !== 'not-planned',
        ...closingValuesOf(values),
      });
    }
    const milestone = findSprintMilestone(prepared.milestones, repo, sprint.number, sprint.team);
    const description = formatMilestoneDescription({
      startedOn:
        (milestone === undefined
          ? undefined
          : (parseMilestoneDescription(milestone.description).startedOn ?? milestone.startDate)) ??
        sprint.startedOn,
      closedOn,
      summary: { sprint: sprint.number, team: sprint.team, rows },
      time: {
        sprint: sprint.number,
        team: sprint.team,
        tasks: timeTasks
          .filter((task) => sameRepo(task.ref.repo, repo))
          .map((task) => ({
            issue: task.ref.number,
            type: task.type,
            assignee: task.assignee,
            trackedHours: hoursByRef.get(task.ref) ?? 0,
          }))
          .filter((task) => task.trackedHours > 0),
      },
    });
    await client.updateMilestone(repo.path, sprint.name, {
      description,
      dueDate: closedOn,
      state: 'closed',
    });
    entry.milestoneClosed = true;
    entry.complete = true;
  };

  /**
   * The closing comments of `numbers` in `repo`, in the same order. A deleted issue has none.
   * Throws when the comments of an issue cannot be read.
   */
  const readClosings = (
    repo: RepoRef,
    numbers: readonly number[],
    sprint: SprintId,
  ): Promise<FoundClosing[]> => {
    const client = clientOf(repo);
    return Promise.all(
      numbers.map((issue) =>
        limit(async () => {
          try {
            const records = sprintRecordsOf(
              await client.listComments(repo.path, issue),
              sprint.sprint,
              sprint.team,
            );
            return { closing: records.closing, corrupted: records.closingCorrupted };
          } catch (error) {
            if (error instanceof ForgeNotFoundError) {
              return { closing: null, corrupted: false };
            }
            throw error;
          }
        }),
      ),
    );
  };

  /**
   * The mismatches between the milestone summary of `sprint` in `repo` and the closing comments
   * of its issues. A read that fails is pushed to `repoWarnings`, with the mismatches found so far.
   */
  const repoMismatches = async (
    read: ClosingSprintsRead,
    sprint: Sprint,
    repo: RepoRef,
    repoWarnings: RepoWarning[],
  ): Promise<SprintMismatch[]> => {
    const { number, team } = sprint;
    const title = sprint.name;
    const milestone = findSprintMilestone(read.milestones, repo, number, team);
    if (milestone === undefined) return [];
    const summary = parseMilestoneDescription(milestone.description).summary;
    if (summary === undefined || !inSprint(summary, number, team)) {
      // An open milestone without summary is a sprint that is not closed yet.
      if (milestone.state === 'open') return [];
      return [
        {
          code: 'missing-summary',
          repo,
          message: `The ${title} milestone of ${describeRepo(repo)} is closed but has no KanbAI summary.`,
        },
      ];
    }
    const mismatches: SprintMismatch[] = [];
    if (summary.kind === 'corrupted') {
      mismatches.push({
        code: 'corrupted-summary',
        repo,
        message: `The summary in the ${title} milestone of ${describeRepo(repo)} was edited and cannot be read.`,
      });
    }
    let issues: readonly IssueSnapshot[];
    try {
      issues = await clientOf(repo).listIssuesByMilestone(repo.path, title);
    } catch (error) {
      repoWarnings.push({
        repo,
        code: 'unreachable',
        message: `The issues of the ${title} milestone of ${describeRepo(repo)} could not be read: ${errorMessage(error)}`,
      });
      return mismatches;
    }
    const rows = summary.kind === 'summary' ? summary.rows : null;
    const numbers = [
      ...new Set([...(rows ?? []).map((row) => row.issue), ...issues.map((issue) => issue.number)]),
    ].sort((a, b) => a - b);
    let found: FoundClosing[];
    try {
      found = await readClosings(repo, numbers, { sprint: number, team });
    } catch (error) {
      repoWarnings.push({
        repo,
        code: 'unreachable',
        message: `The comments of the ${title} issues of ${describeRepo(repo)} could not be read: ${errorMessage(error)}`,
      });
      return mismatches;
    }
    numbers.forEach((issue, index) => {
      const mismatch = closingMismatch(
        { repo, number: issue },
        found[index] ?? { closing: null, corrupted: false },
        rows,
        title,
      );
      if (mismatch !== null) mismatches.push(mismatch);
    });
    return mismatches;
  };

  return {
    async prepareClosing() {
      const prepared = await prepare();
      if (prepared === null) return noActiveSprint();
      return {
        ok: true,
        sprint: prepared.sprint.number,
        team: prepared.sprint.team,
        startedOn: prepared.sprint.startedOn,
        tasks: prepared.tasks,
        time: { tasks: await prepareTime(prepared) },
        warnings: [...prepared.warnings, ...(await labelWarnings(prepared))],
      };
    },

    async validateClosing(request) {
      const prepared = await prepare();
      if (prepared === null) return noActiveSprint();
      const checked = checkRequest(prepared, request);
      if (!checked.ok) return checked;
      const { checks, hoursChecks } = checked;
      return {
        ok: true,
        sprint: prepared.sprint.number,
        checks,
        hoursChecks,
        canClose:
          checks.every((check) => check.violations.length === 0) &&
          hoursChecks.every((check) => check.violations.length === 0),
      };
    },

    async close(request) {
      const prepared = await prepare();
      if (prepared === null) return noActiveSprint();
      const { sprint } = prepared;
      const checked = checkRequest(prepared, request);
      if (!checked.ok) return checked;
      const { checks, hoursChecks } = checked;
      const refused = closeRefusal(checks, hoursChecks);
      if (refused !== null) return refused;

      const timeTasks = await prepareTime(prepared);
      const hoursByRef = closingHours(prepared.tasks, hoursChecks, timeTasks);
      const entryOf = entriesByTask(prepared.tasks, checks);
      const closedOn = closingDate(prepared) ?? context.today();

      const progress: MutableRepoCloseProgress[] = sprint.repos.map(({ repo }) => ({
        repo,
        commented: [],
        reestimated: [],
        partlyReestimated: [],
        carriedOver: [],
        milestoneClosed: false,
        complete: false,
      }));
      for (const entry of progress) {
        try {
          await closeInRepo(entry, prepared, entryOf, hoursByRef, timeTasks, closedOn);
        } catch (error) {
          for (const item of progress) context.invalidate(item.repo);
          const wrote = progress.some(
            (item) =>
              item.milestoneClosed ||
              item.commented.length > 0 ||
              item.reestimated.length > 0 ||
              item.partlyReestimated.length > 0 ||
              item.carriedOver.length > 0,
          );
          if (!wrote) throw error;
          throw new SprintCloseIncompleteError(
            sprint.number,
            progress.map(copyProgress),
            entry.repo,
            error,
          );
        }
        context.invalidate(entry.repo);
      }
      return {
        ok: true,
        sprint: sprint.number,
        closedOn,
        repos: progress.map(copyProgress),
      };
    },

    async checkConsistency(number) {
      const read = await context.readSprints();
      const found = findSprint(read, number);
      if (!found.ok) return found;
      const { sprint } = found;
      const repoWarnings = [...read.repoWarnings];
      const perRepo = await Promise.all(
        sprint.repos.map(({ repo }) => repoMismatches(read, sprint, repo, repoWarnings)),
      );
      return {
        ok: true,
        sprint: number,
        team: sprint.team,
        mismatches: perRepo.flat(),
        repoWarnings,
      };
    },
  };
}

// ---------------------------------------------------------------------------------------------
// Helpers

/** `RepoCloseProgress`, filled while the closing writes. */
interface MutableRepoCloseProgress {
  repo: RepoRef;
  commented: number[];
  reestimated: number[];
  partlyReestimated: number[];
  carriedOver: number[];
  milestoneClosed: boolean;
  complete: boolean;
}

/** What `checkConsistency` found in the comments of one issue. */
interface FoundClosing {
  readonly closing: SprintClosingRecord | null;
  /** A closing comment is there but was edited and cannot be read. */
  readonly corrupted: boolean;
}

/**
 * The checks of `request` against the prepared sprint: refused when the entries were made for
 * another sprint, else the checks of the entries and of the hours.
 */
function checkRequest(
  prepared: Prepared,
  request: SprintCloseRequest,
):
  | { readonly ok: true; readonly checks: ClosingCheck[]; readonly hoursChecks: HoursCheck[] }
  | SprintMismatchRefusal {
  const mismatch = sprintMismatch(prepared.sprint.number, request.sprint);
  if (mismatch !== null) return mismatch;
  return {
    ok: true,
    checks: checkEntries(prepared.tasks, request.entries, request.acceptCorruptedRecords === true),
    hoursChecks: checkHours(prepared.tasks, request.hours ?? []),
  };
}

function copyProgress(item: MutableRepoCloseProgress): RepoCloseProgress {
  return {
    ...item,
    commented: [...item.commented],
    reestimated: [...item.reestimated],
    partlyReestimated: [...item.partlyReestimated],
    carriedOver: [...item.carriedOver],
  };
}

/**
 * The hours the closing writes for each task: those of a closing comment already posted, else
 * those the user entered, else the tracked ones.
 */
function closingHours(
  tasks: readonly SprintClosingTask[],
  hoursChecks: readonly HoursCheck[],
  timeTasks: readonly SprintTimeTask[],
): Map<TaskRef, number> {
  const hoursOverrides = new Map(hoursChecks.map((check) => [check.ref, roundHours(check.hours)]));
  const savedHours = new Map(tasks.map((task) => [task.ref, task.closing?.trackedHours]));
  return new Map(
    timeTasks.map((task) => [
      task.ref,
      savedHours.get(task.ref) ?? hoursOverrides.get(task.ref) ?? task.trackedHours,
    ]),
  );
}

/** The entry the user gave for each task, as `checkEntries` read it. */
function entriesByTask(
  tasks: readonly SprintClosingTask[],
  checks: readonly ClosingCheck[],
): Map<SprintClosingTask, SprintClosingEntry> {
  const entryOf = new Map<SprintClosingTask, SprintClosingEntry>();
  for (const check of checks) {
    const task = tasks.find((candidate) => candidate.ref === check.ref);
    if (task !== undefined && check.entry !== null) entryOf.set(task, check.entry);
  }
  return entryOf;
}

/**
 * The date the first milestone of the sprint was closed on, undefined when none is: a closing
 * resumed on a later day keeps it.
 */
function closingDate({ sprint, milestones }: Prepared): string | undefined {
  return sprint.repos
    .flatMap(({ repo }) => {
      const milestone = findSprintMilestone(milestones, repo, sprint.number, sprint.team);
      if (milestone?.state !== 'closed') return [];
      const date = parseMilestoneDescription(milestone.description).closedOn;
      return date === undefined ? [] : [date];
    })
    .sort()[0];
}

/**
 * How the closing comment of `task` disagrees with its row of the milestone summary, null when
 * they agree. `rows` is null for a corrupted summary, reported once on its own.
 */
function closingMismatch(
  task: TaskRef,
  { closing, corrupted }: FoundClosing,
  rows: readonly MilestoneSummaryRow[] | null,
  title: string,
): SprintMismatch | null {
  const name = `${task.repo.path}#${String(task.number)}`;
  const row = rows?.find((candidate) => candidate.issue === task.number);
  if (closing === null) {
    if (corrupted) {
      return {
        code: 'corrupted-comment',
        task,
        message: `The ${title} closing comment of ${name} was edited and cannot be read.`,
      };
    }
    if (row !== undefined) {
      return {
        code: 'missing-comment',
        task,
        row,
        message: `${name} is in the ${title} summary but has no closing comment.`,
      };
    }
    return null;
  }
  if (row === undefined) {
    // A corrupted summary has no rows to compare with: it is reported once on its own.
    if (rows === null) return null;
    return {
      code: 'missing-row',
      task,
      comment: closing,
      message: `${name} has a ${title} closing comment but no row in the milestone summary.`,
    };
  }
  const fields = differingFields(closing, row);
  if (fields.length === 0) return null;
  return {
    code: 'differing-values',
    task,
    fields,
    comment: closing,
    row,
    message: `The ${title} closing comment of ${name} and the milestone summary disagree on ${fields.join(', ')}.`,
  };
}

function closingTask(
  repo: RepoRef,
  issue: IssueSnapshot,
  sprint: SprintId,
  comments: readonly ForgeComment[],
): SprintClosingTask {
  const facts = deriveTask(issue, []);
  const records = sprintRecordsOf(comments, sprint.sprint, sprint.team);
  const values = startValuesOf(records, facts.estimate);
  return {
    ref: { repo, number: issue.number },
    title: issue.title,
    webUrl: issue.webUrl,
    assignee: facts.assignee?.login ?? null,
    status: facts.status,
    estimate: facts.estimate,
    estimateAtStart: values.estimateAtStart,
    plannedSp: values.plannedSp,
    planned: values.planned,
    statusAtStart: values.statusAtStart,
    closing: records.closing,
    corruptedRecords: records.startCorrupted,
  };
}

const SP_FIELDS = [
  'estimatedSpAtStart',
  'plannedSp',
  'doneSp',
  'remainingSp',
  'revisedTotal',
] as const;

function differingFields(comment: SprintClosingRecord, row: MilestoneSummaryRow): string[] {
  const fields: string[] = [];
  if (comment.statusAtStart !== row.statusAtStart) fields.push('statusAtStart');
  if (comment.statusAtEnd !== row.statusAtEnd) fields.push('statusAtEnd');
  for (const field of SP_FIELDS) {
    if (!sameSp(comment[field], row[field])) fields.push(field);
  }
  if ((comment.statusAtStart !== 'not-planned') !== row.planned) fields.push('planned');
  return fields;
}

function sameSp(a: StoryPoints | null, b: StoryPoints | null): boolean {
  if (a === null || b === null) return a === b;
  return Math.abs(a - b) <= SP_TOLERANCE;
}

function noActiveSprint(): NoActiveSprintRefusal {
  return refusal('no-active-sprint', 'There is no active sprint to close.', {});
}

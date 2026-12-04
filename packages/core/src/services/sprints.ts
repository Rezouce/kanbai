import {
  requiresStoryPoints,
  rulesForType,
  rulesTeams,
  type RepoRules,
} from '../config/repo-rules.js';
import { userTeam, type UserConfigStore } from '../config/user-config.js';
import {
  formatAddedComment,
  formatMilestoneDescription,
  formatStartComment,
  parseMilestoneDescription,
  sprintName,
} from '../domain/sprint-records.js';
import { formatStoryPoints } from '../domain/story-points.js';
import { deriveTask, isOtherTeam, type TaskFacts } from '../domain/task.js';
import type { IssueSnapshot, RepoRef, Status, StoryPoints, TaskRef } from '../domain/types.js';
import { ForgeError, ForgeNotFoundError } from '../forge/errors.js';
import type { ForgeClient, ForgeMilestone } from '../forge/forge-client.js';
import { localDate, readReadiness, type ReadyBlocker } from './readiness.js';
import {
  capacityWarning,
  createSprintReports,
  type CapacityHistory,
  type SprintReports,
} from './reports.js';
import { createSprintClosing, type SprintClosing } from './sprint-closing.js';
import { sprintRecordsOf } from './sprint-history.js';
import { createSprintTimeReports, type SprintTimeReports } from './sprint-time.js';
import {
  repoKey,
  sameRepo,
  type ForgeProvider,
  type Refusal,
  type RepositoryService,
} from './repositories.js';
import {
  DEFAULT_READ_CONCURRENCY,
  createLimiter,
  otherOpenSprint,
  parseSprintMilestoneTitle,
  sprintMilestoneTitle,
  uniqueRepoWarnings,
  type BacklogFilters,
  type GetTaskResult,
  type RepoWarning,
  type SprintTaskItem,
  type TaskDetail,
  type TaskReadService,
} from './tasks-read.js';
import type { CreateTaskRequest, CreateTaskResult, TaskWriteService } from './tasks-write.js';

/** Tolerance of story points comparisons, so that `0.1 + 0.2` is not above `0.3`. */
const SP_TOLERANCE = 1e-9;

// ---------------------------------------------------------------------------------------------
// Sprint discovery

/** State of a sprint across repositories: every milestone open, every one closed, or both. */
export type SprintState = 'active' | 'closed' | 'mixed';

/** The `Sprint <N>` milestone of one repository. Dates are `YYYY-MM-DD`, null when unknown. */
export interface SprintRepo {
  readonly repo: RepoRef;
  readonly state: 'open' | 'closed';
  /** From the milestone description, else the GitLab start date. */
  readonly startedOn: string | null;
  /** From the milestone description, else the due date of a closed milestone. */
  readonly closedOn: string | null;
}

/**
 * A sprint: the milestones of sprint N of the user's team (`Sprint <N> · <team>`, `Sprint <N>`
 * without team) of every followed repository that has one.
 */
export interface Sprint {
  readonly number: number;
  /** Team of the sprint: the user's, null when they have none. */
  readonly team: string | null;
  /** Sprint name, the title of its milestones: `Sprint 12 · api`, `Sprint 12` without team. */
  readonly name: string;
  readonly state: SprintState;
  /** Repositories in configuration order. */
  readonly repos: readonly SprintRepo[];
  /** Earliest start date of its milestones, null when none is known. */
  readonly startedOn: string | null;
  /** Latest closing date, null unless every milestone is closed and one date is known. */
  readonly closedOn: string | null;
}

/** Something about the sprints KanbAI warns about, without refusing to show them. */
export type SprintWarning =
  | {
      /** Several sprint numbers have open milestones. The highest one is the active sprint. */
      readonly code: 'multiple-open';
      readonly sprints: readonly number[];
      readonly message: string;
    }
  | {
      /** The milestones of one sprint disagree: some open, some closed. */
      readonly code: 'mixed-state';
      readonly sprint: number;
      readonly open: readonly RepoRef[];
      readonly closed: readonly RepoRef[];
      readonly message: string;
    };

export interface ListSprintsResult {
  /** Highest number first. */
  readonly sprints: readonly Sprint[];
  readonly warnings: readonly SprintWarning[];
  /** Repositories whose milestones could not be read. Their sprints are missing. */
  readonly repoWarnings: readonly RepoWarning[];
}

// ---------------------------------------------------------------------------------------------
// Capacity

/** Where the sprint service gets the capacity history from. */
export interface CapacitySource {
  capacityHistory(): Promise<CapacityHistory>;
}

// ---------------------------------------------------------------------------------------------
// Start

/** A task selected to start a sprint, with its planned story points (null for none). */
export interface SprintSelection {
  readonly ref: TaskRef;
  readonly plannedSp: StoryPoints | null;
}

export interface SprintStartPreviewRequest {
  readonly selections: readonly SprintSelection[];
  /**
   * Continue the start of sprint N that stopped half way (`SprintStartIncompleteError`). The
   * active sprint must be N, or there must be no active sprint and N be the next number; the
   * milestones, assignments and start comments already there are kept.
   */
  readonly resume?: number;
}

export interface SprintStartRequest extends SprintStartPreviewRequest {
  /**
   * The codes of the preview warnings the user confirmed. Each warning present must be
   * confirmed; a code of a warning that is not there is ignored.
   */
  readonly confirmations?: readonly SprintStartWarningCode[];
}

/** Why a selected task cannot be part of the sprint. */
export type SelectionViolation =
  | {
      /** The repository is not followed, its rules are invalid, or the issue does not exist. */
      readonly code: 'task-unavailable';
      readonly message: string;
    }
  | { readonly code: 'duplicate'; readonly message: string }
  | {
      /** The task belongs to another team than the user's (`isOtherTeam`). */
      readonly code: 'other-team';
      readonly team: string;
      readonly message: string;
    }
  | {
      /**
       * The task is attached to the open milestone of a sprint of another team (or of a sprint
       * without team): taking it would pull it out of that sprint.
       */
      readonly code: 'in-other-sprint';
      /** Name of that sprint, its milestone title (`Sprint 3 · web`). */
      readonly sprint: string;
      readonly message: string;
    }
  | {
      readonly code: 'not-ready';
      readonly reasons: readonly ReadyBlocker[];
      readonly message: string;
    }
  | { readonly code: 'missing-story-points'; readonly message: string }
  | { readonly code: 'planned-invalid'; readonly message: string }
  | { readonly code: 'planned-negative'; readonly message: string }
  | {
      readonly code: 'planned-above-estimate';
      readonly estimate: StoryPoints | null;
      readonly message: string;
    }
  | { readonly code: 'planned-required'; readonly message: string };

export type SelectionViolationCode = SelectionViolation['code'];

/** What KanbAI read about a selected task. */
export interface SelectedTask {
  readonly title: string;
  readonly status: Status;
  readonly type: string | null;
  readonly team: string | null;
  readonly estimate: StoryPoints | null;
  readonly ready: boolean;
  readonly milestone: string | null;
}

/** One selected task and what is wrong with it. */
export interface SelectionCheck {
  readonly ref: TaskRef;
  readonly plannedSp: StoryPoints | null;
  /** Null when the task could not be read (`task-unavailable`). */
  readonly task: SelectedTask | null;
  readonly violations: readonly SelectionViolation[];
}

/** Warnings that need an explicit confirmation to start. */
export type SprintStartWarning =
  | {
      /** Selected tasks have no planned story points (allowed by their type). */
      readonly code: 'tasks-without-story-points';
      readonly tasks: readonly TaskRef[];
      readonly message: string;
    }
  | {
      /** The planned total deviates from the average capacity by more than 10 %. */
      readonly code: 'capacity-deviation';
      readonly plannedSp: StoryPoints;
      readonly averageSp: StoryPoints;
      /** `abs(planned - average) / average`. */
      readonly deviation: number;
      /** Closed sprints the average is taken over, most recent first. */
      readonly sprints: readonly number[];
      readonly message: string;
    };

export type SprintStartWarningCode = SprintStartWarning['code'];

/** Every `SprintStartWarningCode`, for the validation of a start request. */
export const SPRINT_START_WARNING_CODES = [
  'tasks-without-story-points',
  'capacity-deviation',
] as const satisfies readonly SprintStartWarningCode[];

/** Errors that prevent the start whatever the selection. */
export type SprintStartBlockingError =
  | { readonly code: 'active-sprint-exists'; readonly sprint: number; readonly message: string }
  | { readonly code: 'empty-selection'; readonly message: string }
  | {
      /** `resume` names a sprint that is not the active one. */
      readonly code: 'resume-mismatch';
      readonly resume: number;
      readonly active: number | null;
      readonly message: string;
    };

export interface SprintStartPreview {
  /** Number of the sprint the start creates (or continues with `resume`). */
  readonly sprint: number;
  /** Team of the sprint: the user's, null when they have none. */
  readonly team: string | null;
  readonly selections: readonly SelectionCheck[];
  /** Sum of the planned SP of the selected tasks, empty ones counting 0. */
  readonly totalPlannedSp: StoryPoints;
  /** Capacity of the last closed sprints, which the capacity deviation is computed from. */
  readonly capacity: CapacityHistory;
  readonly warnings: readonly SprintStartWarning[];
  readonly errors: readonly SprintStartBlockingError[];
  /** No blocking error and no violation: `start` succeeds once the warnings are confirmed. */
  readonly canStart: boolean;
}

export type SprintStartRefusal =
  | Refusal<'active-sprint-exists', { readonly sprint: number }>
  | Refusal<'empty-selection', Record<string, never>>
  | Refusal<'resume-mismatch', { readonly resume: number; readonly active: number | null }>
  /**
   * Another start won the race: between the checks and the first write, a sprint became active
   * or the sprint number was taken. Not returned for a `resume`.
   */
  | Refusal<'sprint-started-meanwhile', { readonly sprint: number }>
  | Refusal<'invalid-selection', { readonly selections: readonly SelectionCheck[] }>
  | Refusal<'confirmation-required', { readonly warnings: readonly SprintStartWarning[] }>;

/** What the start wrote in one repository. */
export interface RepoStartProgress {
  readonly repo: RepoRef;
  /** The `Sprint <N>` milestone was created by this call (false when it existed). */
  readonly milestoneCreated: boolean;
  /** Issues attached to the milestone by this call. */
  readonly assigned: readonly number[];
  /** Issues that got their start comment from this call. */
  readonly commented: readonly number[];
  /** Every selected issue of the repository went through. */
  readonly complete: boolean;
}

export type SprintStartResult =
  | {
      readonly ok: true;
      readonly sprint: number;
      readonly team: string | null;
      readonly totalPlannedSp: StoryPoints;
      readonly repos: readonly RepoStartProgress[];
    }
  | SprintStartRefusal;

/**
 * The start stopped on a forge error. What was written stays (the forge is the authority, KanbAI
 * does not roll back); `progress` tells what, repository by repository. Start again with the same
 * selection and `resume: sprint` to finish.
 */
export class SprintStartIncompleteError extends ForgeError {
  override readonly name: string = 'SprintStartIncompleteError';
  readonly sprint: number;
  readonly progress: readonly RepoStartProgress[];

  constructor(
    sprint: number,
    progress: readonly RepoStartProgress[],
    failedRepo: RepoRef,
    cause: unknown,
  ) {
    const reason = cause instanceof Error ? cause.message : String(cause);
    const done = progress
      .filter(
        (entry) =>
          entry.milestoneCreated || entry.assigned.length > 0 || entry.commented.length > 0,
      )
      .map(
        (entry) =>
          `${describeRepo(entry.repo)}: ${entry.milestoneCreated ? 'milestone created, ' : ''}${String(entry.assigned.length)} assigned, ${String(entry.commented.length)} commented`,
      );
    super(
      `Sprint ${String(sprint)} was only partly started: ${describeRepo(failedRepo)} failed (${reason}). ` +
        `Done so far: ${done.length === 0 ? 'nothing' : done.join('; ')}. ` +
        `Nothing was rolled back. Start again with the same selection and resume ${String(sprint)} to finish.`,
      cause instanceof ForgeError
        ? { forge: cause.forge, host: cause.host, status: cause.status, cause }
        : { forge: failedRepo.forge, host: failedRepo.host, status: null, cause },
    );
    this.sprint = sprint;
    this.progress = progress;
  }
}

// ---------------------------------------------------------------------------------------------
// Mid-sprint addition

export type AddToSprintRefusal =
  | Refusal<'no-active-sprint', Record<string, never>>
  | Refusal<'task-unavailable', { readonly task: TaskRef }>
  | Refusal<'other-team', { readonly task: TaskRef; readonly team: string }>
  | Refusal<'in-other-sprint', { readonly task: TaskRef; readonly sprint: string }>
  | Refusal<'not-ready', { readonly task: TaskRef; readonly reasons: readonly ReadyBlocker[] }>
  | Refusal<'missing-story-points', { readonly task: TaskRef }>
  | Refusal<'already-in-sprint', { readonly task: TaskRef; readonly sprint: number }>
  | Refusal<'sprint-milestone-closed', { readonly repo: RepoRef; readonly sprint: number }>;

export type AddToSprintResult =
  | {
      readonly ok: true;
      readonly sprint: number;
      readonly team: string | null;
      /** The `Sprint <N>` milestone did not exist in the task repository and was created. */
      readonly milestoneCreated: boolean;
      /** The task as `TaskReadService.getTask` reads it right after the write. */
      readonly task: TaskDetail;
      readonly warnings: readonly RepoWarning[];
    }
  | AddToSprintRefusal;

/** Refusals of `createInActiveSprint`, checked before the issue is created. */
export type CreateInSprintRefusal =
  | Refusal<'no-active-sprint', Record<string, never>>
  | Refusal<'other-team', { readonly team: string }>
  | Refusal<'missing-story-points', { readonly type: string }>
  | Refusal<'sprint-milestone-closed', { readonly repo: RepoRef; readonly sprint: number }>;

export type CreateInSprintResult =
  | Extract<AddToSprintResult, { readonly ok: true }>
  | CreateInSprintRefusal
  | Exclude<CreateTaskResult, { readonly ok: true }>;

/**
 * The last step `createInActiveSprint` went through: the issue was created (it is in the backlog),
 * attached to the milestone of the sprint (in the sprint, Not planned, without its added comment),
 * or added with its comment (in the sprint; only reading it back failed).
 */
export type SprintAddStep = 'created' | 'attached' | 'added';

/**
 * The task was created, but `createInActiveSprint` stopped before returning it. Nothing is rolled
 * back: KanbAI does not delete the issue. `step` tells how far it went; the request must not be
 * sent again, since it would create a second issue.
 */
export class SprintAddAfterCreateError extends ForgeError {
  override readonly name: string = 'SprintAddAfterCreateError';
  readonly task: TaskRef;
  readonly sprint: number;
  readonly step: SprintAddStep;

  constructor(
    task: TaskRef,
    sprintTitle: string,
    sprint: number,
    step: SprintAddStep,
    cause: unknown,
  ) {
    const reason = cause instanceof Error ? cause.message : String(cause);
    const name = `${task.repo.path}#${String(task.number)}`;
    const messages: Record<SprintAddStep, string> = {
      created:
        `${name} was created, but adding it to ${sprintTitle} failed (${reason}). ` +
        'The task is in the backlog: attach it to the milestone on the forge, or add it once it is Ready.',
      attached:
        `${name} was created and attached to ${sprintTitle}, but its added comment could not be posted (${reason}). ` +
        'The task is in the sprint, Not planned.',
      added:
        `${name} was created and added to ${sprintTitle}, but reading it back failed (${reason}). ` +
        'The task is in the sprint, Not planned.',
    };
    super(
      messages[step],
      cause instanceof ForgeError
        ? { forge: cause.forge, host: cause.host, status: cause.status, cause }
        : { forge: task.repo.forge, host: task.repo.host, status: null, cause },
    );
    this.task = task;
    this.sprint = sprint;
    this.step = step;
  }
}

/** A sprint and its tasks, as the Kanban of the web UI and `kanbai sprint show` show it. */
export interface SprintBoard {
  readonly ok: true;
  /** Null when no sprint is active (and none was asked for). */
  readonly sprint: Sprint | null;
  /** Tasks of the sprint in every readable followed repository, in backlog order. */
  readonly tasks: readonly SprintTaskItem[];
  /** The sprint milestones disagree (`ListSprintsResult.warnings`). */
  readonly sprintWarnings: readonly SprintWarning[];
  /** Repositories that could not be read: their milestones or tasks are missing. */
  readonly warnings: readonly RepoWarning[];
}

/** Where a task stands with the active sprint (`SprintService.taskSprint`). */
export type TaskSprintResult =
  | {
      readonly ok: true;
      /** The active sprint, null when none. */
      readonly activeSprint: Sprint | null;
      /** The task is attached to the milestone of the active sprint: work can start on it. */
      readonly inActiveSprint: boolean;
      /** Repositories whose milestones could not be read. */
      readonly warnings: readonly RepoWarning[];
    }
  | Exclude<GetTaskResult, { readonly ok: true }>;

export type SprintBoardResult =
  SprintBoard | Refusal<'sprint-not-found', { readonly sprint: number }>;

// ---------------------------------------------------------------------------------------------
// Service

export interface SprintServiceOptions {
  readonly config: UserConfigStore;
  readonly repositories: Pick<RepositoryService, 'getRules'>;
  readonly forgeProvider: ForgeProvider;
  /** After each write, the repository's cached reads are dropped and the task is read again. */
  readonly taskReads: Pick<
    TaskReadService,
    'getTask' | 'invalidate' | 'noteAttached' | 'listSprintTasks'
  >;
  /** Creates the task of `createInActiveSprint`. Without it, that method throws. */
  readonly taskWrites?: Pick<TaskWriteService, 'createTask'>;
  /** Default: the closing comments of the forge (`SprintService.capacityHistory`). */
  readonly capacity?: CapacitySource;
  /** Current time, ISO 8601. Default: the system clock. */
  readonly now?: () => string;
  /** IANA time zone of the dates KanbAI writes. The system time zone when left out. */
  readonly timeZone?: string;
  /** Tasks read at the same time. Default `DEFAULT_READ_CONCURRENCY`. */
  readonly concurrency?: number;
}

/**
 * Sprints: discovery from the `Sprint <N>` milestones of the followed repositories, the start of
 * a sprint, the addition of a task to the active sprint, the closing (`SprintClosing`), and the
 * capacity history and meeting report (`SprintReports`).
 * Business refusals are returned, forge errors thrown. Every write re-reads the tasks from the
 * forge first: a preview is never trusted.
 */
export interface SprintService extends SprintClosing, SprintReports, SprintTimeReports {
  /** Every sprint of the followed repositories, grouped by number. */
  listSprints(): Promise<ListSprintsResult>;
  /**
   * The highest sprint with at least one open milestone, null when there is none. Throws when
   * the milestones of a followed repository cannot be read.
   */
  getActiveSprint(): Promise<Sprint | null>;
  /**
   * Sprint `sprint`, by default the active one, with its tasks filtered by `filters`. Unreadable
   * repositories are warnings, never an error: the board shows what can be read. Refuses with
   * `sprint-not-found` when no followed repository has sprint `sprint`.
   */
  sprintBoard(sprint?: number, filters?: BacklogFilters): Promise<SprintBoardResult>;
  /**
   * The active sprint, and whether the task is in it. Unreadable repositories are warnings: the
   * active sprint is the one the readable repositories show.
   */
  taskSprint(ref: TaskRef): Promise<TaskSprintResult>;
  /**
   * Highest `Sprint <N>` found, open or closed, plus 1. Throws when the milestones of a followed
   * repository cannot be read, since the number could then be taken.
   */
  nextSprintNumber(): Promise<number>;
  /** Checks a sprint start without writing anything. */
  previewStart(request: SprintStartPreviewRequest): Promise<SprintStartPreview>;
  /**
   * Starts the sprint: in each repository of the selection, creates the `Sprint <N>` milestone
   * (`Started on <date>.`, GitLab start date), assigns the issues and posts their start comments.
   * Throws `SprintStartIncompleteError` when a forge write fails half way.
   */
  start(request: SprintStartRequest): Promise<SprintStartResult>;
  /**
   * Adds a Ready task to the active sprint: creates the milestone in its repository when
   * missing, assigns the issue and posts the added comment. The task is Not planned.
   */
  addToActiveSprint(ref: TaskRef): Promise<AddToSprintResult>;
  /**
   * Creates a task (`TaskWriteService.createTask`) and adds it to the active sprint, as Not
   * planned, with the added comment. A new task has no approval yet, so Ready for work is not
   * checked; the story points its type requires, the team and the sprint are, before anything is
   * written. Throws `SprintAddAfterCreateError` when the task was created but could not be added.
   */
  createInActiveSprint(request: CreateTaskRequest): Promise<CreateInSprintResult>;
}

interface InspectedTask {
  readonly ok: true;
  readonly repo: RepoRef;
  readonly client: ForgeClient;
  readonly rules: RepoRules;
  readonly issue: IssueSnapshot;
  readonly facts: TaskFacts;
  readonly ready: boolean;
  readonly reasons: readonly ReadyBlocker[];
  /** The team of the task when it is another team than the user's (`isOtherTeam`), else null. */
  readonly otherTeam: string | null;
}

interface Unavailable {
  readonly ok: false;
  readonly message: string;
}

interface SprintsRead {
  /** Team of the user, whose sprints these are. */
  readonly team: string | null;
  readonly sprints: readonly Sprint[];
  readonly warnings: readonly SprintWarning[];
  readonly repoWarnings: readonly RepoWarning[];
  /** First error of a repository whose milestones could not be read. */
  readonly error: unknown;
  /** Milestones by repository key. */
  readonly milestones: ReadonlyMap<string, readonly ForgeMilestone[]>;
}

interface CheckedStart {
  readonly preview: SprintStartPreview;
  readonly tasks: ReadonlyMap<number, InspectedTask>;
  /** Start date of the active sprint when resuming it, null otherwise or when unknown. */
  readonly startedOn: string | null;
}

export function createSprintService(options: SprintServiceOptions): SprintService {
  const { config, repositories, forgeProvider, taskReads } = options;
  const now = options.now ?? (() => new Date().toISOString());
  const today = (): string => localDate(now(), options.timeZone);
  const limit = createLimiter(options.concurrency ?? DEFAULT_READ_CONCURRENCY);
  const clientOf = (repo: RepoRef): ForgeClient => forgeProvider(repo.forge, repo.host);

  const readSprints = async (): Promise<SprintsRead> => {
    const current = await config.read();
    const { repos } = current;
    const team = userTeam(current);
    const reads = await Promise.all(
      repos.map(async (repo) => {
        try {
          return { repo, milestones: await clientOf(repo).listMilestones(repo.path), error: null };
        } catch (error) {
          return { repo, milestones: null, error };
        }
      }),
    );
    const byNumber = new Map<number, SprintRepo[]>();
    const milestones = new Map<string, readonly ForgeMilestone[]>();
    const repoWarnings: RepoWarning[] = [];
    let firstError: unknown = null;
    for (const read of reads) {
      if (read.milestones === null) {
        firstError ??= read.error;
        repoWarnings.push({
          repo: read.repo,
          code: 'unreachable',
          message: `The milestones of ${describeRepo(read.repo)} could not be read: ${errorMessage(read.error)}`,
        });
        continue;
      }
      milestones.set(key(read.repo), read.milestones);
      for (const milestone of read.milestones) {
        const number = parseSprintMilestoneTitle(milestone.title, team);
        if (number === null) continue;
        const list = byNumber.get(number) ?? [];
        list.push(toSprintRepo(read.repo, milestone));
        byNumber.set(number, list);
      }
    }
    const sprints = [...byNumber]
      .sort(([a], [b]) => b - a)
      .map(([number, list]) => toSprint(number, team, list));
    return {
      team,
      sprints,
      warnings: sprintWarnings(sprints),
      repoWarnings,
      error: firstError,
      milestones,
    };
  };

  /** `readSprints`, throwing when a repository could not be read. */
  const readAllSprints = async (): Promise<SprintsRead> => {
    const read = await readSprints();
    if (read.repoWarnings.length > 0) throw read.error;
    return read;
  };

  const reports = createSprintReports({
    readSprints,
    readAllSprints,
    clientOf,
    limit,
    localDateOf: (timestamp) => localDate(timestamp, options.timeZone),
  });
  const capacity: CapacitySource = options.capacity ?? reports;

  /** Reads a task from the forge (never from a cache) and computes its readiness. */
  const inspect = async (ref: TaskRef): Promise<InspectedTask | Unavailable> => {
    const current = await config.read();
    const { repos } = current;
    const repo = repos.find((followed) => sameRepo(followed, ref.repo));
    const name = `${ref.repo.path}#${String(ref.number)}`;
    if (repo === undefined) {
      return { ok: false, message: `${describeRepo(ref.repo)} is not followed.` };
    }
    const rules = await repositories.getRules(repo);
    if (!rules.ok) return { ok: false, message: `${name}: ${rules.message}` };
    const client = clientOf(repo);
    let issue: IssueSnapshot;
    try {
      issue = await client.getIssue(repo.path, ref.number);
    } catch (error) {
      if (error instanceof ForgeNotFoundError) {
        return {
          ok: false,
          message: `${describeRepo(repo)} has no issue #${String(ref.number)}, or your account cannot see it.`,
        };
      }
      throw error;
    }
    const readiness = await readReadiness(client, repo.path, issue, rules.rules);
    const teams = rulesTeams(rules.rules);
    const facts = deriveTask(issue, Object.keys(rules.rules.types), teams);
    return {
      ok: true,
      repo,
      client,
      rules: rules.rules,
      issue,
      facts,
      ready: readiness.ready,
      reasons: readiness.reasons,
      otherTeam: isOtherTeam(facts.team, teams, userTeam(current)) ? facts.team : null,
    };
  };

  const checkStart = async (request: SprintStartPreviewRequest): Promise<CheckedStart> => {
    const sprints = await readAllSprints();
    const { team } = sprints;
    const active = activeSprintOf(sprints.sprints);
    const errors: SprintStartBlockingError[] = [];
    let sprint: number;
    if (request.resume === undefined) {
      sprint = (sprints.sprints[0]?.number ?? 0) + 1;
      if (active !== null) {
        errors.push({
          code: 'active-sprint-exists',
          sprint: active.number,
          message: `${active.name} is active. Close it before starting another sprint.`,
        });
      }
    } else {
      sprint = request.resume;
      // With no active sprint, resuming the next sprint is a plain start: the interrupted start
      // wrote nothing, or KanbAI could not tell.
      const next = (sprints.sprints[0]?.number ?? 0) + 1;
      const resumable =
        active === null ? request.resume === next : active.number === request.resume;
      if (!resumable) {
        // Written by hand: `sprintName` throws on a number that is not a sprint number.
        const resumed = `Sprint ${String(request.resume)}${team === null ? '' : ` · ${team}`}`;
        errors.push({
          code: 'resume-mismatch',
          resume: request.resume,
          active: active?.number ?? null,
          message:
            active === null
              ? `There is no active sprint to resume: ${resumed} cannot be continued.`
              : `${active.name} is the active sprint, not ${resumed}.`,
        });
      }
    }
    if (request.selections.length === 0) {
      errors.push({ code: 'empty-selection', message: 'Select at least one task.' });
    }

    const seen = new Set<string>();
    const tasks = new Map<number, InspectedTask>();
    const selections = await Promise.all(
      request.selections.map(async (selection, index): Promise<SelectionCheck> => {
        const id = `${key(selection.ref.repo)}#${String(selection.ref.number)}`;
        if (seen.has(id)) {
          return {
            ref: selection.ref,
            plannedSp: selection.plannedSp,
            task: null,
            violations: [{ code: 'duplicate', message: 'The task is selected twice.' }],
          };
        }
        seen.add(id);
        const inspected = await limit(() => inspect(selection.ref));
        if (!inspected.ok) {
          return {
            ref: selection.ref,
            plannedSp: selection.plannedSp,
            task: null,
            violations: [{ code: 'task-unavailable', message: inspected.message }],
          };
        }
        tasks.set(index, inspected);
        return {
          ref: { repo: inspected.repo, number: selection.ref.number },
          plannedSp: selection.plannedSp,
          task: selectedTask(inspected),
          violations: selectionViolations(
            inspected,
            selection.plannedSp,
            otherOpenSprint(
              inspected.issue.milestone,
              sprints.milestones.get(key(inspected.repo)),
              team,
            ),
          ),
        };
      }),
    );

    const totalPlannedSp = selections.reduce((sum, check) => {
      const planned = check.plannedSp;
      return isFiniteNumber(planned) && planned >= 0 ? sum + planned : sum;
    }, 0);
    const warnings: SprintStartWarning[] = [];
    const withoutSp = selections.filter(
      (check) => check.task !== null && check.plannedSp === null && check.violations.length === 0,
    );
    if (withoutSp.length > 0) {
      warnings.push({
        code: 'tasks-without-story-points',
        tasks: withoutSp.map((check) => check.ref),
        message: `${String(withoutSp.length)} selected ${withoutSp.length === 1 ? 'task has' : 'tasks have'} no planned story points.`,
      });
    }
    const history = await capacity.capacityHistory();
    const deviation = capacityWarning(totalPlannedSp, history.sprints);
    if (deviation !== null) {
      warnings.push({
        code: 'capacity-deviation',
        plannedSp: totalPlannedSp,
        averageSp: deviation.average,
        deviation: deviation.deviation,
        sprints: history.sprints.map((entry) => entry.sprint),
        message: `${formatSp(totalPlannedSp)} SP planned, ${String(Math.round(deviation.deviation * 100))} % away from the average capacity of ${formatSp(deviation.average)} SP.`,
      });
    }
    const canStart =
      errors.length === 0 && selections.every((check) => check.violations.length === 0);
    return {
      preview: {
        sprint,
        team,
        selections,
        totalPlannedSp,
        capacity: history,
        warnings,
        errors,
        canStart,
      },
      tasks,
      startedOn: request.resume === undefined ? null : (active?.startedOn ?? null),
    };
  };

  /** Creates the milestone of `sprint` in `repo` when missing. Returns whether it was created. */
  const ensureMilestone = async (
    repo: RepoRef,
    client: ForgeClient,
    existing: readonly ForgeMilestone[],
    sprint: number,
    team: string | null,
    startedOn: string,
  ): Promise<{ created: boolean; milestone: ForgeMilestone }> => {
    const title = sprintMilestoneTitle(sprint, team);
    const found = existing.find((milestone) => milestone.title === title);
    if (found !== undefined) return { created: false, milestone: found };
    const milestone = await client.createMilestone(repo.path, {
      title,
      description: formatMilestoneDescription({ startedOn }),
      startDate: startedOn,
    });
    return { created: true, milestone };
  };

  /** Whether the issue has a KanbAI start or added comment for `sprint` of `team`. */
  const hasSprintComment = async (
    client: ForgeClient,
    repo: RepoRef,
    number: number,
    sprint: number,
    team: string | null,
    kinds: readonly ('start' | 'added')[],
  ): Promise<boolean> => {
    const records = sprintRecordsOf(await client.listComments(repo.path, number), sprint, team);
    return kinds.some((kind) => records[kind] !== null);
  };

  /**
   * Adds an inspected task to the active sprint: creates the milestone of its repository when
   * missing, attaches the issue, posts the added comment, then reads the task back. `progress`
   * records the writes that went through.
   */
  const attach = async (
    inspected: InspectedTask,
    active: Sprint,
    team: string | null,
    existing: readonly ForgeMilestone[],
    progress: { attached: boolean; commented: boolean } = { attached: false, commented: false },
  ): Promise<Extract<AddToSprintResult, { readonly ok: true }>> => {
    const { repo, client, issue, facts } = inspected;
    const sprint = active.number;
    const title = sprintMilestoneTitle(sprint, team);
    const name = `${repo.path}#${String(issue.number)}`;
    const ensured = await ensureMilestone(
      repo,
      client,
      existing,
      sprint,
      team,
      active.startedOn ?? today(),
    );
    if (issue.milestone !== title) {
      await client.updateIssue(repo.path, issue.number, { milestone: title });
    }
    progress.attached = true;
    await client.createComment(
      repo.path,
      issue.number,
      formatAddedComment({
        sprint,
        team,
        statusAtEntry: facts.status,
        estimatedSp: facts.estimate,
      }),
    );
    progress.commented = true;
    taskReads.invalidate(repo);
    taskReads.noteAttached(repo, { sprint, team }, [issue.number]);
    const read = await taskReads.getTask({ repo, number: issue.number });
    if (!read.ok) {
      throw new Error(`${name} was added to ${title}, but reading it back failed: ${read.message}`);
    }
    return {
      ok: true,
      sprint,
      team,
      milestoneCreated: ensured.created,
      task: read.task,
      warnings: read.warnings,
    };
  };

  const closing = createSprintClosing({
    readSprints,
    readAllSprints,
    clientOf,
    today,
    now,
    timeZone: options.timeZone,
    limit,
    invalidate: (repo) => taskReads.invalidate(repo),
  });
  const time = createSprintTimeReports({
    readSprints,
    clientOf,
    limit,
    now,
    timeZone: options.timeZone,
  });

  return {
    ...closing,
    ...reports,
    ...time,

    async listSprints() {
      const { sprints, warnings, repoWarnings } = await readSprints();
      return { sprints, warnings, repoWarnings };
    },

    async getActiveSprint() {
      return activeSprintOf((await readAllSprints()).sprints);
    },

    async taskSprint(ref) {
      const [read, found] = await Promise.all([readSprints(), taskReads.getTask(ref)]);
      if (!found.ok) return found;
      const activeSprint = activeSprintOf(read.sprints);
      return {
        ok: true,
        activeSprint,
        inActiveSprint: activeSprint !== null && isInSprint(found.task, activeSprint),
        warnings: read.repoWarnings,
      };
    },

    async sprintBoard(number, filters = {}) {
      const read = await readSprints();
      const sprint =
        number === undefined
          ? activeSprintOf(read.sprints)
          : read.sprints.find((candidate) => candidate.number === number);
      if (sprint === undefined) {
        return refusal(
          'sprint-not-found',
          `Sprint ${String(number)} does not exist in the followed repositories.`,
          { sprint: number ?? 0 },
        );
      }
      const tasks =
        sprint === null ? null : await taskReads.listSprintTasks(sprint.number, filters);
      return {
        ok: true,
        sprint,
        tasks: tasks?.items ?? [],
        sprintWarnings: read.warnings,
        warnings: uniqueRepoWarnings([...read.repoWarnings, ...(tasks?.warnings ?? [])]),
      };
    },

    async nextSprintNumber() {
      return ((await readAllSprints()).sprints[0]?.number ?? 0) + 1;
    },

    async previewStart(request) {
      return (await checkStart(request)).preview;
    },

    async start(request) {
      const { preview, tasks, startedOn: resumedOn } = await checkStart(request);
      const [blocking] = preview.errors;
      if (blocking !== undefined) {
        switch (blocking.code) {
          case 'active-sprint-exists':
            return refusal(blocking.code, blocking.message, { sprint: blocking.sprint });
          case 'empty-selection':
            return refusal(blocking.code, blocking.message, {});
          case 'resume-mismatch':
            return refusal(blocking.code, blocking.message, {
              resume: blocking.resume,
              active: blocking.active,
            });
        }
      }
      if (!preview.canStart) {
        const invalid = preview.selections.filter((check) => check.violations.length > 0);
        return refusal(
          'invalid-selection',
          `${String(invalid.length)} selected ${invalid.length === 1 ? 'task cannot' : 'tasks cannot'} be part of the sprint: ${invalid
            .map(
              (check) =>
                `${check.ref.repo.path}#${String(check.ref.number)} (${check.violations.map((violation) => violation.code).join(', ')})`,
            )
            .join('; ')}.`,
          { selections: preview.selections },
        );
      }
      const confirmed = new Set(request.confirmations ?? []);
      const unconfirmed = preview.warnings.filter((warning) => !confirmed.has(warning.code));
      if (unconfirmed.length > 0) {
        return refusal(
          'confirmation-required',
          `Confirm before starting: ${unconfirmed.map((warning) => warning.message).join(' ')}`,
          { warnings: unconfirmed },
        );
      }

      const { sprint, team } = preview;
      // Milestones are read again: `checkStart` read them, but a resume needs the current list,
      // and another start may have created the sprint while the tasks were checked.
      const current = await readAllSprints();
      const { milestones } = current;
      if (request.resume === undefined) {
        const [latest] = current.sprints;
        const started =
          activeSprintOf(current.sprints) ??
          (latest !== undefined && latest.number >= sprint ? latest : null);
        if (started !== null) {
          return refusal(
            'sprint-started-meanwhile',
            `${started.name} was started by someone else while this start was being checked. Nothing was written.`,
            { sprint: started.number },
          );
        }
      }
      // A resumed start keeps the date the sprint started on, even on a later day.
      const startedOn = resumedOn ?? today();
      const groups: {
        repo: RepoRef;
        client: ForgeClient;
        items: { task: InspectedTask; plannedSp: StoryPoints | null }[];
      }[] = [];
      preview.selections.forEach((check, index) => {
        const task = tasks.get(index);
        if (task === undefined) return;
        let group = groups.find((candidate) => sameRepo(candidate.repo, task.repo));
        if (group === undefined) {
          group = { repo: task.repo, client: task.client, items: [] };
          groups.push(group);
        }
        group.items.push({ task, plannedSp: check.plannedSp });
      });

      const progress: {
        repo: RepoRef;
        milestoneCreated: boolean;
        assigned: number[];
        commented: number[];
        complete: boolean;
      }[] = groups.map((group) => ({
        repo: group.repo,
        milestoneCreated: false,
        assigned: [],
        commented: [],
        complete: false,
      }));
      const title = sprintMilestoneTitle(sprint, team);
      for (const [index, group] of groups.entries()) {
        const entry = progress[index];
        if (entry === undefined) continue;
        try {
          const ensured = await ensureMilestone(
            group.repo,
            group.client,
            milestones.get(key(group.repo)) ?? [],
            sprint,
            team,
            startedOn,
          );
          entry.milestoneCreated = ensured.created;
          for (const { task, plannedSp } of group.items) {
            const { issue, facts } = task;
            if (issue.milestone !== title) {
              await group.client.updateIssue(group.repo.path, issue.number, { milestone: title });
              entry.assigned.push(issue.number);
            }
            const resumed =
              request.resume !== undefined &&
              (await hasSprintComment(group.client, group.repo, issue.number, sprint, team, [
                'start',
              ]));
            if (!resumed) {
              await group.client.createComment(
                group.repo.path,
                issue.number,
                formatStartComment({
                  sprint,
                  team,
                  statusAtStart: facts.status,
                  estimatedSp: facts.estimate,
                  plannedSp,
                }),
              );
              entry.commented.push(issue.number);
            }
          }
          entry.complete = true;
        } catch (error) {
          for (const done of groups) taskReads.invalidate(done.repo);
          const wrote = progress.some(
            (item) =>
              item.milestoneCreated || item.assigned.length > 0 || item.commented.length > 0,
          );
          // Nothing written and no sprint to resume: the start simply failed, retry it as is.
          // A write can land on the forge and still fail (a timeout, a proxy error), so the
          // milestone is looked for before concluding that nothing was written.
          if (!wrote && request.resume === undefined) {
            const landed = await group.client
              .listMilestones(group.repo.path)
              .then((list) => list.some((milestone) => milestone.title === title))
              .catch(() => null);
            if (landed === false) throw error;
            if (landed === true) entry.milestoneCreated = true;
          }
          throw new SprintStartIncompleteError(
            sprint,
            progress.map((item) => ({ ...item })),
            group.repo,
            error,
          );
        }
        taskReads.invalidate(group.repo);
        taskReads.noteAttached(
          group.repo,
          { sprint, team },
          group.items.map(({ task }) => task.issue.number),
        );
      }
      return {
        ok: true,
        sprint,
        team,
        totalPlannedSp: preview.totalPlannedSp,
        repos: progress.map((item) => ({ ...item })),
      };
    },

    async addToActiveSprint(ref) {
      const sprints = await readAllSprints();
      const active = activeSprintOf(sprints.sprints);
      if (active === null) {
        return refusal(
          'no-active-sprint',
          'There is no active sprint. Start a sprint to add tasks to it.',
          {},
        );
      }
      const inspected = await inspect(ref);
      if (!inspected.ok) return refusal('task-unavailable', inspected.message, { task: ref });
      const { repo, client, rules, issue, facts } = inspected;
      const task: TaskRef = { repo, number: issue.number };
      const name = `${repo.path}#${String(issue.number)}`;
      const sprint = active.number;
      const { team } = sprints;
      const title = sprintMilestoneTitle(sprint, team);

      const attached = issue.milestone === title;
      if (
        attached &&
        (await hasSprintComment(client, repo, issue.number, sprint, team, ['start', 'added']))
      ) {
        return refusal('already-in-sprint', `${name} is already in ${title}.`, {
          task,
          sprint,
        });
      }
      const otherSprint = otherOpenSprint(issue.milestone, sprints.milestones.get(key(repo)), team);
      if (otherSprint !== null) {
        return refusal(
          'in-other-sprint',
          `${name} is in ${otherSprint}, a sprint of another team that is still open. Take it out of that sprint first.`,
          { task, sprint: otherSprint },
        );
      }
      if (inspected.otherTeam !== null) {
        return refusal(
          'other-team',
          `${name} belongs to the team ${inspected.otherTeam}, not to ${team ?? 'yours'}.`,
          { task, team: inspected.otherTeam },
        );
      }
      if (!inspected.ready) {
        return refusal(
          'not-ready',
          `${name} is not Ready for work: ${inspected.reasons.map((reason) => reason.message).join(' ')}`,
          { task, reasons: inspected.reasons },
        );
      }
      if (facts.estimate === null && requiresStoryPoints(rules, facts.type)) {
        return refusal(
          'missing-story-points',
          `${name} has no estimate, and its type requires story points. Estimate it first.`,
          { task },
        );
      }
      const existing = sprints.milestones.get(key(repo)) ?? [];
      const milestone = existing.find((candidate) => candidate.title === title);
      if (milestone?.state === 'closed') {
        return refusal(
          'sprint-milestone-closed',
          `The ${title} milestone of ${describeRepo(repo)} is closed. Reopen it on the forge to add tasks to it.`,
          { repo, sprint },
        );
      }

      return attach(inspected, active, team, existing);
    },
    async createInActiveSprint(request) {
      if (options.taskWrites === undefined) {
        throw new Error('createInActiveSprint needs the task write service.');
      }
      const sprints = await readAllSprints();
      const active = activeSprintOf(sprints.sprints);
      if (active === null) {
        return refusal(
          'no-active-sprint',
          'There is no active sprint. Start a sprint to add tasks to it.',
          {},
        );
      }
      const sprint = active.number;
      const { team } = sprints;
      const title = sprintMilestoneTitle(sprint, team);
      // The checks that need the rules: `createTask` refuses an unfollowed repository, invalid
      // rules or an unknown type itself.
      const repo = (await config.read()).repos.find((followed) => sameRepo(followed, request.repo));
      if (repo !== undefined) {
        const rules = await repositories.getRules(repo);
        if (rules.ok) {
          const teams = rulesTeams(rules.rules);
          if (request.team !== undefined && isOtherTeam(request.team, teams, team)) {
            return refusal(
              'other-team',
              `The team ${request.team} is not ${team ?? 'yours'}: a task of another team cannot enter ${title}.`,
              { team: request.team },
            );
          }
          if (
            rulesForType(rules.rules, request.type) !== null &&
            request.storyPoints === undefined &&
            requiresStoryPoints(rules.rules, request.type)
          ) {
            return refusal(
              'missing-story-points',
              `The type ${request.type} requires story points to enter ${title}. Give an estimate.`,
              { type: request.type },
            );
          }
        }
        const milestone = sprints.milestones
          .get(key(repo))
          ?.find((candidate) => candidate.title === title);
        if (milestone?.state === 'closed') {
          return refusal(
            'sprint-milestone-closed',
            `The ${title} milestone of ${describeRepo(repo)} is closed. Reopen it on the forge to add tasks to it.`,
            { repo, sprint },
          );
        }
      }

      const created = await options.taskWrites.createTask(request);
      if (!created.ok) return created;
      const ref: TaskRef = { repo: created.task.repo, number: created.task.number };
      const progress = { attached: false, commented: false };
      try {
        const inspected = await inspect(ref);
        if (!inspected.ok) throw new Error(inspected.message);
        return await attach(
          inspected,
          active,
          team,
          sprints.milestones.get(key(inspected.repo)) ?? [],
          progress,
        );
      } catch (error) {
        taskReads.invalidate(ref.repo);
        if (progress.attached) taskReads.noteAttached(ref.repo, { sprint, team }, [ref.number]);
        const step = progress.commented ? 'added' : progress.attached ? 'attached' : 'created';
        throw new SprintAddAfterCreateError(ref, title, sprint, step, error);
      }
    },
  };
}

// ---------------------------------------------------------------------------------------------
// Helpers

function toSprintRepo(repo: RepoRef, milestone: ForgeMilestone): SprintRepo {
  const parsed = parseMilestoneDescription(milestone.description);
  return {
    repo,
    state: milestone.state,
    startedOn: parsed.startedOn ?? milestone.startDate ?? null,
    closedOn:
      parsed.closedOn ?? (milestone.state === 'closed' ? (milestone.dueDate ?? null) : null),
  };
}

function toSprint(number: number, team: string | null, repos: readonly SprintRepo[]): Sprint {
  const open = repos.filter((repo) => repo.state === 'open').length;
  const state: SprintState = open === repos.length ? 'active' : open === 0 ? 'closed' : 'mixed';
  const started = repos.flatMap((repo) => (repo.startedOn === null ? [] : [repo.startedOn])).sort();
  const closed = repos.flatMap((repo) => (repo.closedOn === null ? [] : [repo.closedOn])).sort();
  return {
    number,
    team,
    name: sprintName(number, team),
    state,
    repos,
    startedOn: started[0] ?? null,
    closedOn: state === 'closed' ? (closed.at(-1) ?? null) : null,
  };
}

function sprintWarnings(sprints: readonly Sprint[]): SprintWarning[] {
  const warnings: SprintWarning[] = [];
  const open = sprints.filter((sprint) => sprint.state !== 'closed');
  const [active] = open;
  if (active !== undefined && open.length > 1) {
    warnings.push({
      code: 'multiple-open',
      sprints: open.map((sprint) => sprint.number),
      message: `${open.map((sprint) => sprint.name).join(', ')} all have open milestones. ${active.name} is the active one; close the others on the forge.`,
    });
  }
  for (const sprint of sprints) {
    if (sprint.state !== 'mixed') continue;
    const openRepos = sprint.repos.filter((repo) => repo.state === 'open').map((repo) => repo.repo);
    const closedRepos = sprint.repos
      .filter((repo) => repo.state === 'closed')
      .map((repo) => repo.repo);
    warnings.push({
      code: 'mixed-state',
      sprint: sprint.number,
      open: openRepos,
      closed: closedRepos,
      message: `The ${sprint.name} milestones disagree: open in ${openRepos.map(describeRepo).join(', ')}, closed in ${closedRepos.map(describeRepo).join(', ')}.`,
    });
  }
  return warnings;
}

/** The highest sprint with at least one open milestone. `sprints` is sorted highest first. */
/**
 * The active sprint of a list of sprints, highest number first (`listSprints`): the highest
 * number with at least one open milestone. Null when every sprint is closed.
 */
export function activeSprintOf<S extends Pick<Sprint, 'state'>>(sprints: readonly S[]): S | null {
  return sprints.find((sprint) => sprint.state !== 'closed') ?? null;
}

/** Whether a task is attached to the milestone of `sprint` (`Sprint <N>`, of its team). */
export function isInSprint(
  task: { readonly milestone: string | null },
  sprint: Pick<Sprint, 'name'>,
): boolean {
  return task.milestone === sprint.name;
}

function selectedTask(task: InspectedTask): SelectedTask {
  return {
    title: task.issue.title,
    status: task.facts.status,
    type: task.facts.type,
    team: task.facts.team,
    estimate: task.facts.estimate,
    ready: task.ready,
    milestone: task.issue.milestone,
  };
}

function selectionViolations(
  task: InspectedTask,
  plannedSp: StoryPoints | null,
  otherSprint: string | null,
): SelectionViolation[] {
  const violations: SelectionViolation[] = [];
  const { estimate, type } = task.facts;
  const required = requiresStoryPoints(task.rules, type);
  if (otherSprint !== null) {
    violations.push({
      code: 'in-other-sprint',
      sprint: otherSprint,
      message: `The task is in ${otherSprint}, a sprint of another team that is still open.`,
    });
  }
  if (task.otherTeam !== null) {
    violations.push({
      code: 'other-team',
      team: task.otherTeam,
      message: `The task belongs to the team ${task.otherTeam}.`,
    });
  }
  // Approvals are not required to plan a task: only the other Ready conditions are checked.
  const reasons = task.reasons.filter((reason) => reason.code !== 'missing-approvals');
  if (reasons.length > 0) {
    violations.push({
      code: 'not-ready',
      reasons,
      message: `Not Ready for work: ${reasons.map((reason) => reason.message).join(' ')}`,
    });
  }
  if (estimate === null && required) {
    violations.push({
      code: 'missing-story-points',
      message: 'The task has no estimate, and its type requires story points.',
    });
  }
  if (plannedSp === null) {
    if (required) {
      violations.push({
        code: 'planned-required',
        message: 'Planned story points are required for this type.',
      });
    }
  } else if (!isFiniteNumber(plannedSp) || !canFormat(plannedSp)) {
    violations.push({
      code: 'planned-invalid',
      message: `Planned story points "${String(plannedSp)}" are not a valid number.`,
    });
  } else if (plannedSp < 0) {
    violations.push({
      code: 'planned-negative',
      message: 'Planned story points cannot be negative.',
    });
  } else if (estimate !== null && plannedSp > estimate + SP_TOLERANCE) {
    // A task without estimate may still be planned: nothing caps its planned story points.
    violations.push({
      code: 'planned-above-estimate',
      estimate,
      message: `Planned story points (${formatSp(plannedSp)}) cannot exceed the estimate (${formatSp(estimate)}).`,
    });
  }
  return violations;
}

function isFiniteNumber(value: unknown): value is number {
  return typeof value === 'number' && Number.isFinite(value);
}

function canFormat(value: number): boolean {
  try {
    formatStoryPoints(Math.abs(value));
    return true;
  } catch {
    return false;
  }
}

function formatSp(value: number): string {
  try {
    return formatStoryPoints(value);
  } catch {
    return String(value);
  }
}

function refusal<const Code extends string, const Details>(
  code: Code,
  message: string,
  details: Details,
): Refusal<Code, Details> {
  return { ok: false, code, message, details };
}

function key(repo: RepoRef): string {
  return repoKey(repo);
}

function describeRepo(repo: RepoRef): string {
  return `${repo.host}/${repo.path}`;
}

function errorMessage(error: unknown): string {
  return error instanceof Error ? error.message : String(error);
}

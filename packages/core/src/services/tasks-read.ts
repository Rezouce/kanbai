import { requiresStoryPoints, rulesTeams, type RepoRules } from '../config/repo-rules.js';
import { userTeam, type UserConfigStore } from '../config/user-config.js';
import { backlogComparator, compareBacklog, type BacklogSort } from '../domain/backlog.js';
import { parseIssueBody, type Criterion } from '../domain/issue-body.js';
import { BLOCKED_LABEL } from '../domain/labels.js';
import {
  parseSprintComment,
  parseSprintName,
  parseTaskEventComment,
  type CorruptedSprintRecord,
  type SprintAddedRecord,
  type SprintClosingRecord,
  type SprintId,
  type SprintRecord,
  type SprintStartRecord,
  type TaskEventRecord,
} from '../domain/sprint-records.js';
import { deriveTask, isOtherTeam, sameLogin, type Anomaly } from '../domain/task.js';
import { isTracked, trackedIntervals, type TrackedInterval } from '../domain/time-tracking.js';
import type {
  ForgeUser,
  IssueSnapshot,
  Priority,
  RepoRef,
  Status,
  StoryPoints,
  TaskRef,
} from '../domain/types.js';
import { ForgeNotFoundError } from '../forge/errors.js';
import type {
  ForgeChangeRequest,
  ForgeClient,
  ForgeComment,
  ForgeLabelEvent,
  ForgeMilestone,
  ForgeStateEvent,
  ForgeStatusEvent,
  RepoBacklogBundle,
  RepoSprintBoardBundle,
} from '../forge/forge-client.js';
import { migrateInProgressLabel } from './native-status.js';
import { readReadiness, writeReadiness, type Readiness, type ReadyBlocker } from './readiness.js';
import {
  REPO_RULES_FILE,
  type ForgeProvider,
  type GetRulesResult,
  type InvalidRulesRefusal,
  type MissingRulesRefusal,
  type RepoNotFoundRefusal,
  type RepoRulesSource,
  type RepositoryService,
} from './repositories.js';
import {
  createLimiter,
  ignoreRejection,
  DEFAULT_READ_CONCURRENCY,
  batchValue,
  describeRepo,
  errorMessage,
  readStatusEvents,
  groupByHost,
  refFormatter,
  repoKey,
  type Refusal,
  type RepoWarning,
  withLateIssues,
} from './common.js';
import { sprintRecordsByName, sprintRecordsOf } from './sprint-history.js';
import {
  activeSprintNumber,
  isSprintOfOtherTeam,
  otherOpenSprint,
  sprintMilestoneTitle,
} from './sprint-model.js';

type RefFormatter = ReturnType<typeof refFormatter>;

const byNumber = (a: IssueSnapshot, b: IssueSnapshot): number => a.number - b.number;

/** A task as the backlog lists it. */
export interface BacklogItem {
  /**
   * CLI reference, `<repo-path>#<number>`, prefixed with `<host>/` when two followed
   * repositories share the path.
   */
  readonly ref: string;
  readonly repo: RepoRef;
  readonly number: number;
  readonly title: string;
  readonly url: string;
  readonly createdAt: string;
  readonly updatedAt: string;
  readonly status: Status;
  readonly blocked: boolean;
  /** In progress with its time tracking paused. */
  readonly paused: boolean;
  readonly type: string | null;
  /** Team key of the single `team:*` label, null when none or several, or the repository declares no team. */
  readonly team: string | null;
  readonly priority: Priority;
  readonly estimate: StoryPoints | null;
  readonly assignee: ForgeUser | null;
  readonly milestone: string | null;
  /**
   * Name of the open sprint of another team the task is attached to (`otherOpenSprint`), null
   * when it is in none: it cannot enter a sprint of the user's team (`in-other-sprint`).
   */
  readonly otherSprint: string | null;
  /**
   * Teams whose next sprint the task is queued for (`next-sprint` labels): null for the sprints
   * without team, else the team key.
   */
  readonly nextSprintTeams: readonly (string | null)[];
  /** The task is queued for the next sprint of the user's team (`next-sprint` label). */
  readonly nextSprint: boolean;
  /**
   * The task has no estimate and its type requires story points (`requiresStoryPoints`): it
   * cannot enter a sprint (`missing-story-points`).
   */
  readonly missingStoryPoints: boolean;
  /** Ready for work. The `ready` label was brought in line with it. */
  readonly ready: boolean;
  /** Why the task is not Ready, empty when it is. */
  readonly readyReasons: readonly ReadyBlocker[];
  readonly anomalies: readonly Anomaly[];
}

/** A login on one host (`github.com`, case-insensitive). */
export interface HostAssignee {
  readonly host: string;
  readonly login: string;
}

/**
 * Backlog filters. Each one is multi-valued (a task matches when it matches one of the values)
 * and they combine (a task must match every filter given). A filter left out, or empty, matches
 * every task.
 */
export interface BacklogFilters {
  /** Repository path (`acme/api`) or host and path (`github.com/acme/api`), case-insensitive. */
  readonly repo?: readonly string[];
  /** Type key (`bugfix`), null for tasks without a single type. */
  readonly type?: readonly (string | null)[];
  readonly priority?: readonly Priority[];
  readonly status?: readonly Status[];
  /**
   * Assignee login, null for unassigned tasks, or a login on one host only (`@me`, whose login
   * differs from host to host): it matches the tasks of the repositories of that host.
   */
  readonly assignee?: readonly (string | null | HostAssignee)[];
  readonly ready?: readonly boolean[];
  readonly blocked?: readonly boolean[];
  /** Milestone title, null for tasks without milestone. */
  readonly milestone?: readonly (string | null)[];
  /** Sprint number: matches the tasks of the milestone of sprint N of the user's team. */
  readonly sprint?: readonly number[];
  /** Only the tasks with at least one anomaly. */
  readonly anomaliesOnly?: boolean;
}

export interface BacklogResult {
  /** Open tasks of every readable followed repository, in the order asked (backlog order by default). */
  readonly items: readonly BacklogItem[];
  readonly warnings: readonly RepoWarning[];
}

/** A task of a sprint, as the Kanban shows it: open or closed. */
export interface SprintTaskItem extends BacklogItem {
  /**
   * The task has a start comment of the sprint and no added comment. False for a task added
   * during the sprint, or attached to the milestone on the forge (Not planned).
   */
  readonly planned: boolean;
}

export interface SprintTasksResult {
  readonly sprint: number;
  /** Team of the sprint: the user's, null when they have none. */
  readonly team: string | null;
  /** Tasks of the `Sprint <N>` milestone of every readable followed repository, in backlog order. */
  readonly items: readonly SprintTaskItem[];
  readonly warnings: readonly RepoWarning[];
}

export interface AvailableForAgentsResult {
  /** The active sprint, null when there is none (then `items` is empty). */
  readonly sprint: number | null;
  /** Team of the sprint: the user's, null when they have none. */
  readonly team: string | null;
  /** To do, unassigned, not blocked tasks of the active sprint, in backlog order. */
  readonly items: readonly BacklogItem[];
  readonly warnings: readonly RepoWarning[];
}

/** A comment of a task. KanbAI-generated comments carry what was parsed from them. */
export interface TaskComment extends ForgeComment {
  /** Whether the comment starts with a KanbAI header. */
  readonly generated: boolean;
  /**
   * What KanbAI reads from a generated comment: a sprint record, a corrupted sprint record (its
   * header is intact but its table is not), or a task event. Null for other comments.
   */
  readonly record: SprintRecord | CorruptedSprintRecord | TaskEventRecord | null;
}

/** One period during which the task had the `blocked` label. */
export interface BlockCycle {
  /** When the label was added. Null when the forge has no event for it. */
  readonly blockedAt: string | null;
  readonly blockedBy: string | null;
  /** Reason of the `KanbAI · Blocked` comment nearest to the block, null when there is none. */
  readonly reason: string | null;
  /** When the label was removed, null while the task is still blocked. */
  readonly unblockedAt: string | null;
  readonly unblockedBy: string | null;
}

/** What the comments of a task say about one sprint. */
export interface TaskSprintHistory {
  readonly sprint: number;
  /** Team of the sprint, null for a sprint without team. */
  readonly team: string | null;
  /** State of the sprint milestone in the task repository, null when it has none. */
  readonly milestoneState: 'open' | 'closed' | null;
  /** Whether the issue is attached to this sprint milestone now. */
  readonly current: boolean;
  readonly start: SprintStartRecord | null;
  readonly added: SprintAddedRecord | null;
  /**
   * The task was taken out of the sprint (a removed comment, with no start or added comment
   * after it) and is not attached to its milestone again.
   */
  readonly removed: boolean;
  readonly closing: SprintClosingRecord | null;
  /** Sprint comments of this sprint that could not be read. */
  readonly corrupted: readonly CorruptedSprintRecord[];
  /**
   * Not a start comment alone: the task was added during the sprint, attached on the forge, or a
   * start or added comment of the sprint cannot be read. The rule of the Kanban, the closing and
   * the reports.
   */
  readonly notPlanned: boolean;
}

/** Everything KanbAI shows about one task. */
export interface TaskDetail extends BacklogItem {
  readonly authorLogin: string;
  readonly description: string;
  /**
   * Where the browser opens the files the description and comments link as `/uploads/…` (GitLab:
   * `https://<host>/-/project/<id>`), null on GitHub. See `IssueSnapshot.uploadsUrl`.
   */
  readonly uploadsUrl: string | null;
  readonly definitionOfDone: {
    /** Content of the section, null when the body has none. */
    readonly text: string | null;
    readonly criteria: readonly Criterion[];
  };
  /** Comments, oldest first. */
  readonly comments: readonly TaskComment[];
  /** Block cycles, oldest first. */
  readonly blockHistory: readonly BlockCycle[];
  /** One entry per sprint the task was part of, lowest sprint first. */
  readonly sprintHistory: readonly TaskSprintHistory[];
  /**
   * Pull/merge requests linked to the issue, open or merged: those that close it, then those that
   * only mention it. A hint only.
   */
  readonly linkedChangeRequests: readonly ForgeChangeRequest[];
  /**
   * Time tracking, derived from the label, state and native status events. The status events come
   * with the task bundle, else from `ForgeClient.listStatusEvents`.
   */
  readonly timeTracking: TaskTimeTracking;
}

/** The time tracked on a task, in every sprint and outside sprints. */
export interface TaskTimeTracking {
  /** Tracked now: open, In progress and not paused. */
  readonly running: boolean;
  /**
   * Tracked periods, oldest first; the last one has `to: null` while running. The total is
   * computed by the reader (`trackedMs`), so that a running period counts up to now.
   */
  readonly intervals: readonly TrackedInterval[];
}

/** The repository of the task is not followed. */
export type TaskRepoNotFollowedRefusal = Refusal<'not-followed', { readonly repo: RepoRef }>;

/** The repository has no issue with that number (or it is a pull/merge request). */
export type TaskNotFoundRefusal = Refusal<'task-not-found', { readonly task: TaskRef }>;

export type GetTaskResult =
  | { readonly ok: true; readonly task: TaskDetail; readonly warnings: readonly RepoWarning[] }
  | TaskRepoNotFollowedRefusal
  | TaskNotFoundRefusal
  | RepoNotFoundRefusal
  | MissingRulesRefusal
  | InvalidRulesRefusal;

export interface TaskReadServiceOptions {
  readonly config: UserConfigStore;
  readonly forgeProvider: ForgeProvider;
  /** Rules of the followed repositories, cached by the repository service. */
  readonly repositories: Pick<RepositoryService, 'getRules' | 'rulesRefused' | 'refresh'> &
    Partial<Pick<RepositoryService, 'needsLabelProvisioning' | 'registerRead'>>;
  /**
   * Number of the active sprint of the user's team, null when there is none. Default: the highest
   * N with an open milestone of that team in a followed repository.
   */
  readonly activeSprint?: () => Promise<number | null>;
  /** Tasks whose readiness is computed at the same time. Default `DEFAULT_READ_CONCURRENCY`. */
  readonly concurrency?: number;
}

/**
 * Reads of the backlog and of task details, for the UI and the CLI. Every task it returns had
 * its readiness synchronized (`readReadiness`, then `writeReadiness`), so the `ready` label is
 * kept in line here.
 * Forge reads are cached in memory per repository until `invalidate` or `refreshAll`.
 */
export interface TaskReadService {
  /**
   * Open issues of every followed repository whose rules are valid, filtered, in the order of
   * `sort` (backlog order, `priority`, by default), without the tasks of other teams
   * (`isOtherTeam`). Repositories that cannot be read are reported in `warnings`, never thrown.
   */
  listBacklog(filters?: BacklogFilters, sort?: BacklogSort): Promise<BacklogResult>;
  /** Tasks of the active sprint that are To do, unassigned and not blocked. */
  listAvailableForAgents(): Promise<AvailableForAgentsResult>;
  /**
   * Tasks of the milestones of sprint N of the user's team, open and closed, filtered, in backlog
   * order, each with whether it was planned. Repositories that cannot be read are reported in
   * `warnings`.
   */
  listSprintTasks(sprint: number, filters?: BacklogFilters): Promise<SprintTasksResult>;
  /**
   * Everything about one task, open or closed. Business refusals are returned; other forge
   * errors are thrown.
   */
  getTask(ref: TaskRef): Promise<GetTaskResult>;
  /** Milestones of `repo`, cached per repository until `invalidate(repo)` or `refreshAll()`. */
  listMilestones(repo: RepoRef): Promise<readonly ForgeMilestone[]>;
  /**
   * Starts the sprint board bundle read of every followed repository, when the forge has one:
   * rules, labels, milestones, and the issues and comments of open milestones are then read
   * together, instead of one after the other. Resolves once the reads that need cached milestones
   * to start are done; the others are shared by the reads that follow.
   */
  primeSprintBoard?(): Promise<void>;
  /**
   * Starts reading the milestones of `repos` not read yet, several repositories of a host in one
   * request when the forge can, for the `listMilestones` calls that follow.
   */
  primeMilestones?(repos: readonly RepoRef[]): void;
  /** Forgets what was read from a repository: the next read goes to the forge. */
  invalidate(repo: RepoRef): void;
  /**
   * Tells that KanbAI just attached these issues to the milestone of `sprint`. The forge may
   * list a milestone's issues a few seconds after they were attached (GitHub does): until it
   * lists them, or for `ATTACHED_HINT_MS` at most, the sprint reads fetch them one by one
   * (`getIssue` is up to date at once) and keep those still in the milestone.
   */
  noteAttached(repo: RepoRef, sprint: SprintId, numbers: readonly number[]): void;
  /**
   * The issues noted by `noteAttached` for the milestone of `sprint` that the forge may not list
   * yet. Reads of the sprint milestone read them one by one too.
   */
  attachedLately(repo: RepoRef, sprint: SprintId): readonly number[];
  /**
   * Tells that KanbAI just created this issue. The forge may list a new issue a moment after
   * creating it: until it lists it, or for `CREATED_HINT_MS` at most, the backlog reads fetch it
   * by number (`getIssue` is up to date at once) and keep it while it is open, so that it shows
   * at its place in every order and filter of `listBacklog`.
   */
  noteCreated(repo: RepoRef, number: number): void;
  /** Forgets everything read, the repository rules included. */
  refreshAll(): void;
}

interface Read<T> {
  readonly value: T;
  readonly warnings: readonly RepoWarning[];
}

interface RepoCache {
  /**
   * Reference of issue 0 under the followed repositories the task reads were made with: the
   * references they hold are stale once another followed repository shares the path, or no longer.
   */
  refStyle: string | undefined;
  backlog: Promise<Read<readonly BacklogItem[]>> | undefined;
  /** Open issues as the forge gives them, read before the rules are known (`loadOpenIssues`). */
  openIssues: Promise<IssueSnapshot[]> | undefined;
  milestones: Promise<readonly ForgeMilestone[]> | undefined;
  readonly tasks: Map<number, Promise<Read<TaskDetail>>>;
  /** What a task detail reads from the forge, by issue number, read before the rules are known. */
  readonly taskSources: Map<number, Promise<TaskSources>>;
  /** Tasks of a sprint milestone, by milestone title. */
  readonly sprints: Map<string, Promise<Read<readonly SprintTaskItem[]>>>;
  /** Issues of a sprint milestone as the forge gives them, by milestone title. */
  readonly sprintIssues: Map<string, Promise<IssueSnapshot[]>>;
  /**
   * Comments of issues already fetched together with a sprint milestone bundle, keyed by
   * milestone title → issue number. Saves per-issue `listComments` calls on Kanban loads.
   */
  readonly sprintComments: Map<string, ReadonlyMap<number, readonly ForgeComment[]>>;
  /**
   * Open milestones a sprint board bundle answered for without their issues (too many open
   * milestones, or issues, for the bundle): an open Kanban does not send the bundle again for
   * them. Their issues are read over REST when a screen shows them.
   */
  readonly unbundledSprints: Set<string>;
}

/** The forge reads of a task detail, which do not depend on the repository rules. */
interface TaskSources {
  readonly issue: IssueSnapshot;
  readonly comments: readonly ForgeComment[];
  readonly labelEvents: readonly ForgeLabelEvent[];
  readonly stateEvents: readonly ForgeStateEvent[];
  readonly statusEvents: readonly ForgeStatusEvent[];
  readonly milestones: readonly ForgeMilestone[];
  readonly linkedChangeRequests: readonly ForgeChangeRequest[];
}

type RulesRead =
  | { readonly ok: true; readonly rules: RepoRules; readonly warnings: readonly RepoWarning[] }
  | Exclude<GetRulesResult, { ok: true }>;

/** How long issues KanbAI attached to a sprint are read one by one while the forge does not list them. */
export const ATTACHED_HINT_MS = 5 * 60 * 1000;

/** How long issues KanbAI created are read one by one while the forge does not list them. */
export const CREATED_HINT_MS = 5 * 60 * 1000;

/** What readiness reads from a snapshot of an issue: two snapshots alike here sync alike. */
function snapshotKey(issue: IssueSnapshot): string {
  return JSON.stringify([
    issue.updatedAt,
    issue.state,
    [...issue.labels].sort(),
    issue.title,
    issue.body,
    issue.milestone,
    issue.status?.id ?? null,
  ]);
}

export function createTaskReadService(options: TaskReadServiceOptions): TaskReadService {
  const { config, forgeProvider, repositories } = options;
  const limit = createLimiter(options.concurrency ?? DEFAULT_READ_CONCURRENCY);
  const caches = new Map<string, RepoCache>();
  // Last label provisioning error of each repository, reported until it succeeds or `refreshAll`.
  // `getRules` reports it only on the read that ran provisioning.
  const provisioningErrors = new Map<string, string>();
  // Readiness syncs running, by issue: concurrent reads of the same snapshot of an issue share one
  // sync, so that they do not both write the `ready` label.
  const syncing = new Map<
    string,
    { readonly snapshot: string; readonly promise: Promise<Read<Readiness>> }
  >();

  /**
   * The cache of a repository. Given the reference formatter of the current followed
   * repositories, it first forgets the task reads made under another reference style (a
   * repository of the same path followed or unfollowed since), so that no stale reference is shown.
   */
  const cacheOf = (repo: RepoRef, refs?: RefFormatter): RepoCache => {
    const key = repoKey(repo);
    let cache = caches.get(key);
    if (cache === undefined) {
      cache = {
        refStyle: undefined,
        backlog: undefined,
        openIssues: undefined,
        milestones: undefined,
        tasks: new Map(),
        taskSources: new Map(),
        sprints: new Map(),
        sprintIssues: new Map(),
        sprintComments: new Map(),
        unbundledSprints: new Set(),
      };
      caches.set(key, cache);
    }
    if (refs !== undefined) {
      const style = refs(repo, 0);
      if (cache.refStyle !== undefined && cache.refStyle !== style) {
        cache.backlog = undefined;
        cache.tasks.clear();
        cache.sprints.clear();
      }
      cache.refStyle = style;
    }
    return cache;
  };

  const clientOf = (repo: RepoRef): ForgeClient => forgeProvider(repo.forge, repo.host);

  /**
   * Starts `read` before the rules of `repo` are known, unless they were refused last time: a
   * broken repository costs no read in vain until its rules are read without refusal.
   */
  const readEarly = (repo: RepoRef, read: () => Promise<unknown>): void => {
    if (!repositories.rulesRefused(repo)) ignoreRejection(read());
  };

  /**
   * Forgets the reads made before the rules of `repo` were known, once they turn out refused: when
   * the rules are fixed, the screens read the forge again instead of showing what was read then.
   */
  const forgetEarlyReads = (repo: RepoRef): void => {
    const cache = cacheOf(repo);
    cache.openIssues = undefined;
    cache.milestones = undefined;
    cache.sprintIssues.clear();
    cache.sprintComments.clear();
    cache.unbundledSprints.clear();
    cache.taskSources.clear();
  };

  /** The rules of `repo`. A refusal or a failure forgets the reads started before them. */
  const readRules = async (repo: RepoRef): Promise<RulesRead> => {
    const read = await repositories.getRules(repo).catch((error: unknown) => {
      forgetEarlyReads(repo);
      throw error;
    });
    if (!read.ok) {
      forgetEarlyReads(repo);
      return read;
    }
    const key = repoKey(repo);
    if (read.labelProvisioningError !== undefined) {
      provisioningErrors.set(key, read.labelProvisioningError);
    } else if (read.labels !== undefined) {
      provisioningErrors.delete(key);
    }
    const error = provisioningErrors.get(key);
    const warnings: RepoWarning[] =
      error === undefined
        ? []
        : [
            {
              repo,
              code: 'label-provisioning-failed',
              message: `The KanbAI labels of ${describeRepo(repo)} could not be created: ${error}`,
            },
          ];
    return { ok: true, rules: read.rules, warnings };
  };

  /**
   * Moves the issue from `status:in-progress` to its native status when the repository has them
   * (`migrateInProgressLabel`), then syncs its readiness (`readReadiness`, then `writeReadiness`).
   * When bringing the forge in line fails (read-only access, a forge error), the computed readiness
   * is kept and each failure becomes a warning of its own (`status-migration-failed`,
   * `readiness-sync-failed`), so that one issue does not hide its repository.
   *
   * A sync of the same snapshot already running is shared. A sync of another snapshot (the issue
   * changed in between, a write by KanbAI for one) is waited for, then the issue is read again and
   * synced from there (from the caller's snapshot when that read fails): readiness never comes from
   * an older snapshot than the caller's, and the `ready` label is written from the labels the
   * previous sync left.
   */
  const sync = (
    client: ForgeClient,
    repo: RepoRef,
    ref: string,
    issue: IssueSnapshot,
    rules: RepoRules,
  ): Promise<Read<Readiness>> => {
    const key = `${repoKey(repo)}#${String(issue.number)}`;
    const snapshot = snapshotKey(issue);
    const running = syncing.get(key);
    if (running?.snapshot === snapshot) return running.promise;
    const current = async (): Promise<IssueSnapshot> => {
      if (running === undefined) return issue;
      await running.promise.catch(() => undefined);
      // When the read fails, the caller's snapshot is still newer than the one the sync used.
      return limit(() => client.getIssue(repo.path, issue.number)).catch(() => issue);
    };
    const promise = current().then((latest) =>
      limit(() => syncSnapshot(client, repo, ref, latest, rules)),
    );
    const entry = {
      snapshot,
      promise: promise.finally(() => {
        if (syncing.get(key) === entry) syncing.delete(key);
      }),
    };
    syncing.set(key, entry);
    return entry.promise;
  };

  const syncSnapshot = async (
    client: ForgeClient,
    repo: RepoRef,
    ref: string,
    issue: IssueSnapshot,
    rules: RepoRules,
  ): Promise<Read<Readiness>> => {
    const warnings: RepoWarning[] = [];
    try {
      await migrateInProgressLabel(client, repo.path, issue);
    } catch (error) {
      warnings.push({
        repo,
        code: 'status-migration-failed',
        message: `KanbAI could not move ${ref} from the status:in-progress label to an In progress status: ${errorMessage(error)}`,
      });
    }
    const readiness = readReadiness(issue, rules);
    try {
      await writeReadiness(client, repo.path, issue, readiness);
    } catch (error) {
      warnings.push({
        repo,
        code: 'readiness-sync-failed',
        message: `KanbAI could not bring the ready label of ${ref} in line: ${errorMessage(error)}`,
      });
    }
    return { value: readiness, warnings };
  };

  /** Issues KanbAI just created, by repository: number → until when it is read by number. */
  const created = new Map<string, Map<number, number>>();

  /** The numbers created in `repo` lately, the expired hints dropped. */
  const createdIn = (repo: RepoRef): Map<number, number> => {
    const hints = created.get(repoKey(repo)) ?? new Map<number, number>();
    const now = Date.now();
    for (const [number, until] of hints) if (now > until) hints.delete(number);
    return hints;
  };

  /**
   * Merges open issues returned by the forge with recently created issues (`noteCreated`) that
   * the forge may not list yet.
   */
  const mergeLateOpenIssues = async (
    client: ForgeClient,
    repo: RepoRef,
    listed: readonly IssueSnapshot[],
  ): Promise<IssueSnapshot[]> => {
    const hints = createdIn(repo);
    const hinted = [...hints.keys()];
    const issues = await withLateIssues(
      client,
      repo.path,
      listed,
      hinted,
      limit,
      (issue) => issue.state === 'open',
    );
    const kept = new Set(issues.map((issue) => issue.number));
    for (const number of hinted) if (!kept.has(number)) hints.delete(number);
    for (const issue of listed) hints.delete(issue.number);
    return issues;
  };

  /**
   * The open issues of `repo`: those the forge lists, plus those KanbAI created lately that it
   * does not list yet, read by number and kept while open. A listed, closed or deleted one is no
   * longer hinted.
   */
  const openIssues = async (client: ForgeClient, repo: RepoRef): Promise<IssueSnapshot[]> => {
    const listed = await client.listOpenIssues(repo.path);
    return mergeLateOpenIssues(client, repo, listed);
  };

  const loadOpenIssues = (repo: RepoRef) => {
    const cache = cacheOf(repo);
    return memo(
      () => cache.openIssues,
      (promise) => (cache.openIssues = promise),
      () => openIssues(clientOf(repo), repo),
    );
  };

  /**
   * Hands the repository and rules file of a bundle to the repository service, which reads them
   * over REST when the bundle failed (`null`).
   */
  const registerBundleRules = (
    repo: RepoRef,
    bundle: Promise<RepoRulesSource | null>,
    includeLabels: boolean,
  ): void => {
    const rules = bundle.then((read) =>
      read === null
        ? null
        : {
            repository: read.repository,
            file: read.file,
            ...(read.labels === undefined ? {} : { labels: read.labels }),
          },
    );
    ignoreRejection(rules);
    repositories.registerRead?.(repo, rules, includeLabels);
  };

  /**
   * Seeds the milestones of `repo` with `read`, started only when they are neither cached nor being
   * read. A failed read is not cached, and its rejection is handled here.
   */
  const seedMilestones = (repo: RepoRef, read: () => Promise<readonly ForgeMilestone[]>): void => {
    const cache = cacheOf(repo);
    ignoreRejection(
      memo(
        () => cache.milestones,
        (promise) => (cache.milestones = promise),
        read,
      ),
    );
  };

  /**
   * Seeds the caches of `repo` with its backlog bundle (null when it failed): rules and labels,
   * milestones and open issues. What the bundle could not give is read with the fine-grained
   * methods, as without bundle.
   */
  const attachBacklogBundle = (
    repo: RepoRef,
    bundle: Promise<RepoBacklogBundle | null>,
    includeLabels: boolean,
  ): void => {
    const cache = cacheOf(repo);
    const client = clientOf(repo);
    registerBundleRules(repo, bundle, includeLabels);
    seedMilestones(repo, () =>
      bundle.then((read) => read?.milestones ?? client.listMilestones(repo.path)),
    );
    ignoreRejection(
      memo(
        () => cache.openIssues,
        (promise) => (cache.openIssues = promise),
        () =>
          bundle.then((read) =>
            read === null
              ? openIssues(client, repo)
              : mergeLateOpenIssues(client, repo, read.openIssues),
          ),
      ),
    );
  };

  /**
   * Caches the sprint issues of a sprint board bundle, with the comments it read: those KanbAI
   * attached lately and the forge does not list yet are added, as `loadSprintIssues` does. An open
   * milestone of `milestones` the bundle left out is not asked to a bundle again.
   * `cache` is the cache of `repo` when the bundle read started: when `invalidate` or `refreshAll`
   * dropped it in between, the answer, older than the write that dropped it, fills nothing.
   */
  const storeSprintIssues = async (
    repo: RepoRef,
    cache: RepoCache,
    milestones: RepoSprintBoardBundle['milestones'],
    milestoneIssues: RepoSprintBoardBundle['milestoneIssues'],
  ): Promise<void> => {
    const client = clientOf(repo);
    for (const milestone of milestones) {
      if (milestone.state === 'open' && !(milestone.title in milestoneIssues)) {
        cache.unbundledSprints.add(milestone.title);
      }
    }
    await Promise.all(
      Object.entries(milestoneIssues).map(async ([title, entries]) => {
        const listed = entries.map((entry) => entry.issue);
        const hinted = attachedTo(repo, title);
        for (const issue of listed) hinted.delete(issue.number);
        const issues =
          hinted.size === 0
            ? listed
            : await withLateIssues(
                client,
                repo.path,
                listed,
                hinted,
                limit,
                (issue) => issue.milestone === title,
              );
        cache.sprintIssues.set(title, Promise.resolve(issues));
        const comments = new Map<number, readonly ForgeComment[]>();
        for (const entry of entries) {
          if (entry.comments !== null) comments.set(entry.issue.number, entry.comments);
        }
        cache.sprintComments.set(title, comments);
      }),
    );
  };

  /**
   * Seeds the caches of `repo` with its sprint board bundle (null when it failed): rules and
   * labels, milestones, and the issues and comments of its open milestones, cached before the
   * milestones are given so that the sprint read that follows finds them.
   */
  const attachSprintBoardBundle = (
    repo: RepoRef,
    bundle: Promise<RepoSprintBoardBundle | null>,
    includeLabels: boolean,
  ): void => {
    const cache = cacheOf(repo);
    registerBundleRules(repo, bundle, includeLabels);
    seedMilestones(repo, () =>
      bundle.then(async (read) => {
        if (read === null) return clientOf(repo).listMilestones(repo.path);
        await storeSprintIssues(repo, cache, read.milestones, read.milestoneIssues);
        return read.milestones;
      }),
    );
  };

  const loadBacklog = (repo: RepoRef, rules: RepoRules, refs: RefFormatter) => {
    const cache = cacheOf(repo, refs);
    return memo(
      () => cache.backlog,
      (promise) => (cache.backlog = promise),
      async () => {
        const client = clientOf(repo);
        // The forge lists in no particular order: by number, warnings come in a stable order.
        const issues = [...(await loadOpenIssues(repo))].sort(byNumber);
        const reads = await Promise.all(
          issues.map(async (issue) => {
            const ref = refs(repo, issue.number);
            const readiness = await sync(client, repo, ref, issue, rules);
            return { item: toItem(repo, ref, issue, rules, readiness.value), readiness };
          }),
        );
        return {
          value: reads.map((read) => read.item),
          warnings: reads.flatMap((read) => read.readiness.warnings),
        };
      },
    );
  };

  const loadMilestones = (repo: RepoRef) => {
    const cache = cacheOf(repo);
    return memo(
      () => cache.milestones,
      (promise) => (cache.milestones = promise),
      () => clientOf(repo).listMilestones(repo.path),
    );
  };

  /** Issues KanbAI just attached to a sprint milestone, by repository and milestone title. */
  const attached = new Map<string, Map<string, { numbers: Set<number>; until: number }>>();

  /** The numbers attached to the sprint milestone `sprint` lately, the expired hints dropped. */
  const attachedTo = (repo: RepoRef, sprint: string): Set<number> => {
    const hint = attached.get(repoKey(repo))?.get(sprint);
    if (hint === undefined) return new Set();
    if (Date.now() > hint.until) {
      attached.get(repoKey(repo))?.delete(sprint);
      return new Set();
    }
    return hint.numbers;
  };

  /**
   * The issues of the sprint milestone `title`, those the forge lists and those KanbAI attached
   * lately (`noteAttached`), without the repository rules: read while the rules are.
   */
  const loadSprintIssues = (repo: RepoRef, title: string) => {
    const { sprintIssues } = cacheOf(repo);
    return memo(
      () => sprintIssues.get(title),
      (promise) =>
        promise === undefined ? sprintIssues.delete(title) : sprintIssues.set(title, promise),
      async () => {
        const hinted = attachedTo(repo, title);
        // A repository without the milestone has no task in the sprint: no issue read when the
        // milestones are known. Unknown, they are not waited for: listing the issues of a missing
        // milestone answers none, and is as quick as reading the milestones first.
        const milestones = await cacheOf(repo).milestones?.catch(() => undefined);
        if (
          hinted.size === 0 &&
          milestones !== undefined &&
          !milestones.some((milestone) => milestone.title === title)
        ) {
          return [];
        }
        const client = clientOf(repo);
        const listed = await client.listIssuesByMilestone(repo.path, title).catch((error) => {
          if (hinted.size > 0 && error instanceof ForgeNotFoundError) return [];
          throw error;
        });
        // The issues the forge does not list yet: read one by one, kept while in the milestone.
        for (const issue of listed) hinted.delete(issue.number);
        return withLateIssues(
          client,
          repo.path,
          listed,
          hinted,
          limit,
          (issue) => issue.milestone === title,
        );
      },
    );
  };

  const loadSprintTasks = (
    repo: RepoRef,
    rules: RepoRules,
    refs: RefFormatter,
    sprint: number,
    team: string | null,
  ) => {
    const { sprints } = cacheOf(repo, refs);
    const title = sprintMilestoneTitle(sprint, team);
    return memo(
      () => sprints.get(title),
      (promise) => (promise === undefined ? sprints.delete(title) : sprints.set(title, promise)),
      async (): Promise<Read<readonly SprintTaskItem[]>> => {
        const client = clientOf(repo);
        const issues = await loadSprintIssues(repo, title);
        const preloadedComments = cacheOf(repo).sprintComments.get(title);
        const reads = await Promise.all(
          issues.map(async (issue) => {
            const ref = refs(repo, issue.number);
            const cachedComments = preloadedComments?.get(issue.number);
            const [readiness, comments] = await Promise.all([
              sync(client, repo, ref, issue, rules),
              cachedComments !== undefined
                ? Promise.resolve(cachedComments)
                : limit(() => client.listComments(repo.path, issue.number)),
            ]);
            const base = toItem(repo, ref, issue, rules, readiness.value);
            const item: SprintTaskItem = {
              ...base,
              nextSprint: base.nextSprintTeams.includes(team),
              planned: sprintRecordsOf(comments, sprint, team).planned,
            };
            return { item, readiness };
          }),
        );
        return {
          value: reads.map((read) => read.item),
          warnings: reads.flatMap((read) => read.readiness.warnings),
        };
      },
    );
  };

  /**
   * Backlog items of every followed repository, without the tasks of other teams, unfiltered and
   * unsorted.
   */
  const readAll = async (): Promise<{
    /** Repositories whose backlog was read. */
    repos: readonly RepoRef[];
    /** Team of the user, null when they have none. */
    team: string | null;
    items: BacklogItem[];
    warnings: RepoWarning[];
  }> => {
    const current = await config.read();
    const { repos } = current;
    const team = userTeam(current);
    const refs = refFormatter(repos);
    // The rules, labels, milestones and open issues of every repository of a host in one bundle
    // read, when the forge has one, ahead of the reads below that then share it.
    const backlogRepos = repos.filter(
      (repo) => !repositories.rulesRefused(repo) && cacheOf(repo).openIssues === undefined,
    );
    for (const hostRepos of groupByHost(backlogRepos)) {
      const client = clientOf(hostRepos[0]);
      if (client.readMultiRepoBacklog === undefined) continue;
      const needsLabels = (repo: RepoRef) => repositories.needsLabelProvisioning?.(repo) ?? false;
      const batch = client.readMultiRepoBacklog(
        hostRepos.map((repo) => repo.path),
        {
          rulesFile: REPO_RULES_FILE,
          includeLabels: hostRepos.some(needsLabels),
          includeMilestones: hostRepos.some((repo) => cacheOf(repo).milestones === undefined),
        },
      );
      for (const repo of hostRepos) {
        attachBacklogBundle(repo, batchValue(batch, repo), needsLabels(repo));
      }
    }
    const results = await Promise.all(
      repos.map(async (repo) => {
        try {
          readEarly(repo, () => loadOpenIssues(repo));
          const rules = await readRules(repo);
          if (!rules.ok) {
            return { repo: null, items: [], warnings: [refusalWarning(repo, rules)] };
          }
          const backlog = await loadBacklog(repo, rules.rules, refs);
          const teams = rulesTeams(rules.rules);
          const visible = backlog.value.filter((item) => !isOtherTeam(item.team, teams, team));
          const sprints = await withOtherSprints(repo, visible, team);
          return {
            repo,
            items: sprints.value,
            warnings: [
              ...rules.warnings,
              ...teamWarnings(repo, teams, team),
              ...backlog.warnings,
              ...sprints.warnings,
            ],
          };
        } catch (error) {
          return { repo: null, items: [], warnings: [unreachableWarning(repo, error)] };
        }
      }),
    );
    return {
      repos: results.flatMap((result) => (result.repo === null ? [] : [result.repo])),
      team,
      items: results.flatMap((result) => result.items),
      warnings: results.flatMap((result) => result.warnings),
    };
  };

  /**
   * The items with their `otherSprint` and `nextSprint`, which depend on the user's team. The milestones are read
   * only when an item is in a sprint of another team; when they cannot be read, none is taken as
   * open (the sprint start checks again) and an `other-sprints-unreadable` warning says so.
   */
  const withOtherSprints = async <T extends BacklogItem>(
    repo: RepoRef,
    items: readonly T[],
    team: string | null,
  ): Promise<Read<T[]>> => {
    if (!items.some((item) => isSprintOfOtherTeam(item.milestone, team))) {
      return {
        value: items.map((item) => ({
          ...item,
          otherSprint: null,
          nextSprint: item.nextSprintTeams.includes(team),
        })),
        warnings: [],
      };
    }
    const warnings: RepoWarning[] = [];
    const milestones = await loadMilestones(repo).catch((error: unknown) => {
      warnings.push(otherSprintsWarning(repo, error));
      return undefined;
    });
    return {
      value: items.map((item) => ({
        ...item,
        otherSprint: otherOpenSprint(item.milestone, milestones, team),
        nextSprint: item.nextSprintTeams.includes(team),
      })),
      warnings,
    };
  };

  const defaultActiveSprint = async (
    repos: readonly RepoRef[],
    team: string | null,
    warnings: RepoWarning[],
  ): Promise<number | null> => {
    const milestones = await Promise.all(
      repos.map(async (repo) => {
        try {
          return await loadMilestones(repo);
        } catch (error) {
          warnings.push(unreachableWarning(repo, error));
          return [];
        }
      }),
    );
    return activeSprintNumber(milestones.flat(), team);
  };

  /**
   * Every forge read of a task detail at the same time, without the repository rules: read while
   * the rules are. A missing issue fails as the issue read does, whatever the other reads answer.
   */
  const loadTaskSources = (repo: RepoRef, number: number) => {
    const cache = cacheOf(repo);
    const { taskSources } = cache;
    return memo(
      () => taskSources.get(number),
      (promise) =>
        promise === undefined ? taskSources.delete(number) : taskSources.set(number, promise),
      async (): Promise<TaskSources> => {
        const client = clientOf(repo);
        if (client.readTaskBundle !== undefined) {
          const includeLabels = repositories.needsLabelProvisioning?.(repo) ?? false;
          const bundle = client.readTaskBundle(repo.path, number, {
            rulesFile: REPO_RULES_FILE,
            includeLabels,
          });
          ignoreRejection(bundle);
          // Concurrent rules, labels and milestones reads share the bundle; when it fails, they
          // read over REST, so that a failed part never passes for a missing repository.
          registerBundleRules(repo, bundle, includeLabels);
          seedMilestones(repo, () =>
            bundle.then(
              (read) => read.milestones,
              () => client.listMilestones(repo.path),
            ),
          );
          const read = await bundle.catch(() => null);
          if (read !== null) {
            if (read.issue === null) {
              throw new ForgeNotFoundError(
                `${describeRepo(repo)} has no issue #${String(number)}.`,
                {
                  forge: repo.forge,
                  host: repo.host,
                  status: 404,
                },
              );
            }
            const statusEvents =
              read.statusEvents ?? (await readStatusEvents(client, repo.path, read.issue));
            return { ...read, issue: read.issue, statusEvents };
          }
        }
        const issue = client.getIssue(repo.path, number);
        const others = Promise.all([
          client.listComments(repo.path, number),
          client.listLabelEvents(repo.path, number),
          client.listStateEvents(repo.path, number),
          loadMilestones(repo),
          client.getLinkedChangeRequests(repo.path, number),
        ]);
        // A missing issue fails as its own read does: the others' failure is then nobody's.
        ignoreRejection(others);
        const read = await issue;
        const [comments, labelEvents, stateEvents, milestones, linkedChangeRequests] = await others;
        const statusEvents = await readStatusEvents(client, repo.path, read);
        return {
          issue: read,
          comments,
          labelEvents,
          stateEvents,
          statusEvents,
          milestones,
          linkedChangeRequests,
        };
      },
    );
  };

  const loadTask = (
    repo: RepoRef,
    refs: RefFormatter,
    number: number,
    rules: RepoRules,
  ): Promise<Read<TaskDetail>> => {
    const { tasks } = cacheOf(repo, refs);
    const ref = refs(repo, number);
    const client = clientOf(repo);
    const read = async (): Promise<Read<TaskDetail>> => {
      const {
        issue,
        comments,
        labelEvents,
        stateEvents,
        statusEvents,
        milestones,
        linkedChangeRequests,
      } = await loadTaskSources(repo, number);
      const { value: readiness, warnings } = await sync(client, repo, ref, issue, rules);
      const item = toItem(repo, ref, issue, rules, readiness);
      const body = parseIssueBody(issue.body);
      const taskComments = comments.map(toTaskComment);
      const task: TaskDetail = {
        ...item,
        authorLogin: issue.authorLogin,
        description: body.description,
        uploadsUrl: issue.uploadsUrl,
        definitionOfDone: { text: body.definitionOfDone, criteria: body.criteria },
        comments: taskComments,
        blockHistory: blockHistory(labelEvents, taskComments, item.blocked),
        sprintHistory: sprintHistory(taskComments, issue.milestone, milestones),
        linkedChangeRequests,
        timeTracking: {
          running: isTracked(issue),
          intervals: trackedIntervals({ issue, labelEvents, stateEvents, statusEvents }),
        },
      };
      return { value: task, warnings };
    };
    return memo(
      () => tasks.get(number),
      (promise) => (promise === undefined ? tasks.delete(number) : tasks.set(number, promise)),
      read,
    );
  };

  return {
    async listBacklog(filters = {}, sort = 'priority') {
      const { team, items, warnings } = await readAll();
      return {
        items: items.filter(matches(filters, team)).sort(backlogComparator(sort)),
        warnings,
      };
    },

    async listAvailableForAgents() {
      const { repos, team, items, warnings } = await readAll();
      const sprint =
        options.activeSprint === undefined
          ? await defaultActiveSprint(repos, team, warnings)
          : await options.activeSprint();
      if (sprint === null) return { sprint, team, items: [], warnings };
      const milestone = sprintMilestoneTitle(sprint, team);
      return {
        sprint,
        team,
        items: items
          .filter(
            (item) =>
              item.milestone === milestone &&
              item.status === 'todo' &&
              item.assignee === null &&
              !item.blocked,
          )
          .sort(compareBacklog),
        warnings,
      };
    },

    async listSprintTasks(sprint, filters = {}) {
      const current = await config.read();
      const { repos } = current;
      const team = userTeam(current);
      const refs = refFormatter(repos);
      const results = await Promise.all(
        repos.map(async (repo) => {
          try {
            readEarly(repo, () => loadSprintIssues(repo, sprintMilestoneTitle(sprint, team)));
            const rules = await readRules(repo);
            if (!rules.ok) return { items: [], warnings: [refusalWarning(repo, rules)] };
            const read = await loadSprintTasks(repo, rules.rules, refs, sprint, team);
            return { items: read.value, warnings: [...rules.warnings, ...read.warnings] };
          } catch (error) {
            return { items: [], warnings: [unreachableWarning(repo, error)] };
          }
        }),
      );
      return {
        sprint,
        team,
        items: results
          .flatMap((result) => result.items)
          .filter(matches(filters, team))
          .sort(compareBacklog),
        warnings: results.flatMap((result) => result.warnings),
      };
    },

    async getTask(task) {
      const current = await config.read();
      const { repos } = current;
      const repo = repos.find((candidate) => repoKey(candidate) === repoKey(task.repo));
      if (repo === undefined) {
        return {
          ok: false,
          code: 'not-followed',
          message: `${describeRepo(task.repo)} is not followed.`,
          details: { repo: task.repo },
        };
      }
      readEarly(repo, () => loadTaskSources(repo, task.number));
      const rules = await readRules(repo);
      if (!rules.ok) return rules;
      try {
        const detail = await loadTask(repo, refFormatter(repos), task.number, rules.rules);
        const sprints = await withOtherSprints(repo, [detail.value], userTeam(current));
        return {
          ok: true,
          task: sprints.value[0] ?? detail.value,
          warnings: [...rules.warnings, ...detail.warnings, ...sprints.warnings],
        };
      } catch (error) {
        if (error instanceof ForgeNotFoundError) {
          return {
            ok: false,
            code: 'task-not-found',
            message: `${describeRepo(repo)} has no issue #${String(task.number)}.`,
            details: { task: { repo, number: task.number } },
          };
        }
        throw error;
      }
    },

    listMilestones(repo) {
      return loadMilestones(repo);
    },

    primeMilestones(repos) {
      const uncached = repos.filter((repo) => cacheOf(repo).milestones === undefined);
      for (const hostRepos of groupByHost(uncached)) {
        const client = clientOf(hostRepos[0]);
        // One repository reads its milestones in one request anyway.
        if (hostRepos.length <= 1 || client.listMultiRepoMilestones === undefined) continue;
        const batch = client.listMultiRepoMilestones(hostRepos.map((repo) => repo.path));
        for (const repo of hostRepos) {
          seedMilestones(repo, () =>
            batchValue(batch, repo).then((read) => read ?? client.listMilestones(repo.path)),
          );
        }
      }
    },

    async primeSprintBoard() {
      const current = await config.read();
      const { repos } = current;
      const team = userTeam(current);
      const cold: RepoRef[] = [];
      const warm: RepoRef[] = [];
      for (const repo of repos) {
        if (repositories.rulesRefused(repo)) continue;
        if (cacheOf(repo).milestones === undefined) cold.push(repo);
        else warm.push(repo);
      }
      const needsLabels = (repo: RepoRef) => repositories.needsLabelProvisioning?.(repo) ?? false;
      const readBoards = (hostRepos: readonly [RepoRef, ...RepoRef[]], includeLabels: boolean) =>
        clientOf(hostRepos[0]).readMultiRepoSprintBoard?.(
          hostRepos.map((repo) => repo.path),
          { rulesFile: REPO_RULES_FILE, includeLabels, team },
        );

      // Started before any wait, so that the rules and milestone reads of the screen share them.
      for (const hostRepos of groupByHost(cold)) {
        const batch = readBoards(hostRepos, hostRepos.some(needsLabels));
        if (batch === undefined) continue;
        for (const repo of hostRepos) {
          attachSprintBoardBundle(repo, batchValue(batch, repo), needsLabels(repo));
        }
      }

      // Milestones already read (the backlog was open before): only the issues of the active sprint
      // are missing, in the repositories that list its milestone, unless cached or answered
      // without them by a bundle already.
      const known = await Promise.all(
        warm.map(async (repo) => ({
          repo,
          milestones: (await cacheOf(repo).milestones?.catch(() => undefined)) ?? [],
        })),
      );
      const active = activeSprintNumber(
        known.flatMap((read) => read.milestones),
        team,
      );
      if (active === null) return;
      const title = sprintMilestoneTitle(active, team);
      const missingRepos = known.flatMap(({ repo, milestones }) => {
        const cache = cacheOf(repo);
        return milestones.some((milestone) => milestone.title === title) &&
          !cache.sprintIssues.has(title) &&
          !cache.unbundledSprints.has(title)
          ? [repo]
          : [];
      });
      const reads: Promise<void>[] = [];
      for (const hostRepos of groupByHost(missingRepos)) {
        const client = clientOf(hostRepos[0]);
        const paths = hostRepos.map((repo) => repo.path);
        if (client.readMultiRepoMilestoneIssues !== undefined) {
          // The milestones are known: only the issues are read (on GitLab, one step instead of two).
          const batch = client.readMultiRepoMilestoneIssues(paths, title);
          for (const repo of hostRepos) {
            const cache = cacheOf(repo);
            reads.push(
              batch.then(async (items) => {
                const item = items.get(repo.path);
                // A failure leaves the issues to `listSprintTasks`, which reads them over REST.
                if (item === undefined || !item.ok) return;
                // Too many issues for the bundle: read over REST once, not asked again.
                if (item.value === null) cache.unbundledSprints.add(title);
                else await storeSprintIssues(repo, cache, [], { [title]: item.value });
              }),
            );
          }
          continue;
        }
        const batch = readBoards(hostRepos, false);
        if (batch === undefined) continue;
        for (const repo of hostRepos) {
          const cache = cacheOf(repo);
          reads.push(
            batchValue(batch, repo).then(async (read) => {
              if (read === null) return;
              // A sprint the bundle left out, or did not even list (deleted since), is read by the
              // screen over REST, which caches it: it is not asked to a bundle again.
              await storeSprintIssues(repo, cache, read.milestones, read.milestoneIssues);
            }),
          );
        }
      }
      // A failed read leaves the issues to `listSprintTasks`, which reads them over REST.
      await Promise.all(reads.map((read) => read.catch(() => undefined)));
    },

    invalidate(repo) {
      caches.delete(repoKey(repo));
    },

    noteAttached(repo, sprint, numbers) {
      if (numbers.length === 0) return;
      const title = sprintMilestoneTitle(sprint.sprint, sprint.team);
      const byRepo =
        attached.get(repoKey(repo)) ?? new Map<string, { numbers: Set<number>; until: number }>();
      const current = attachedTo(repo, title);
      byRepo.set(title, {
        numbers: new Set([...current, ...numbers]),
        until: Date.now() + ATTACHED_HINT_MS,
      });
      attached.set(repoKey(repo), byRepo);
    },

    attachedLately(repo, sprint) {
      return [...attachedTo(repo, sprintMilestoneTitle(sprint.sprint, sprint.team))];
    },

    noteCreated(repo, number) {
      const hints = createdIn(repo);
      hints.set(number, Date.now() + CREATED_HINT_MS);
      created.set(repoKey(repo), hints);
    },

    refreshAll() {
      caches.clear();
      provisioningErrors.clear();
      repositories.refresh();
    },
  };
}

// ---------------------------------------------------------------------------------------------
// Items and filters

function toItem(
  repo: RepoRef,
  ref: string,
  issue: IssueSnapshot,
  rules: RepoRules,
  readiness: Readiness,
): BacklogItem {
  const facts = deriveTask(issue, Object.keys(rules.types), rulesTeams(rules));
  return {
    ref,
    repo,
    number: issue.number,
    title: issue.title,
    url: issue.webUrl,
    createdAt: issue.createdAt,
    updatedAt: issue.updatedAt,
    status: facts.status,
    blocked: facts.blocked,
    paused: facts.paused,
    type: facts.type,
    team: facts.team,
    priority: facts.priority,
    estimate: facts.estimate,
    assignee: facts.assignee,
    milestone: facts.milestone,
    otherSprint: null,
    nextSprintTeams: facts.nextSprintTeams,
    nextSprint: false,
    missingStoryPoints: facts.estimate === null && requiresStoryPoints(rules, facts.type),
    ready: readiness.ready,
    readyReasons: readiness.reasons,
    anomalies: facts.anomalies,
  };
}

function matches(filters: BacklogFilters, team: string | null): (item: BacklogItem) => boolean {
  const oneOf = <T>(values: readonly T[] | undefined, value: T): boolean =>
    values === undefined || values.length === 0 || values.includes(value);
  const repos = filters.repo?.map((repo) =>
    repo
      .trim()
      .replace(/^\/+|\/+$/g, '')
      .toLowerCase(),
  );
  const sprints = filters.sprint?.map((sprint) => sprintMilestoneTitle(sprint, team));
  return (item) =>
    (repos === undefined ||
      repos.length === 0 ||
      repos.includes(item.repo.path.toLowerCase()) ||
      repos.includes(`${item.repo.host}/${item.repo.path}`.toLowerCase())) &&
    oneOf(filters.type, item.type) &&
    oneOf(filters.priority, item.priority) &&
    oneOf(filters.status, item.status) &&
    (filters.assignee === undefined ||
      filters.assignee.length === 0 ||
      filters.assignee.some((value) => assigneeMatches(value, item))) &&
    oneOf(filters.ready, item.ready) &&
    oneOf(filters.blocked, item.blocked) &&
    oneOf(filters.milestone, item.milestone) &&
    (sprints === undefined || sprints.length === 0 || sprints.includes(item.milestone ?? '')) &&
    (filters.anomaliesOnly !== true || item.anomalies.length > 0);
}

function assigneeMatches(value: string | null | HostAssignee, item: BacklogItem): boolean {
  const login = item.assignee?.login ?? null;
  if (value === null || login === null) return value === login;
  // Logins are case-insensitive on GitHub and GitLab.
  if (typeof value === 'string') return sameLogin(value, login);
  return value.host.toLowerCase() === item.repo.host.toLowerCase() && sameLogin(value.login, login);
}

// ---------------------------------------------------------------------------------------------
// Task history

function toTaskComment(comment: ForgeComment): TaskComment {
  const record = parseSprintComment(comment.body) ?? parseTaskEventComment(comment.body);
  return { ...comment, generated: record !== null, record };
}

const time = (timestamp: string): number => Date.parse(timestamp);

/**
 * Block cycles from the `blocked` label events. Each cycle takes the reason of the
 * `KanbAI · Blocked` comment posted during it (after the previous unblock, up to its own unblock)
 * nearest to the time the label was added.
 */
function blockHistory(
  labelEvents: readonly {
    readonly label: string;
    readonly action: 'added' | 'removed';
    readonly actor: string;
    readonly createdAt: string;
  }[],
  comments: readonly TaskComment[],
  blockedNow: boolean,
): BlockCycle[] {
  const cycles: {
    blockedAt: string | null;
    blockedBy: string | null;
    unblockedAt: string | null;
    unblockedBy: string | null;
  }[] = [];
  const events = labelEvents
    .filter((event) => event.label === BLOCKED_LABEL)
    .sort((a, b) => time(a.createdAt) - time(b.createdAt));
  for (const event of events) {
    const open = cycles.at(-1);
    const isOpen = open !== undefined && open.unblockedAt === null;
    if (event.action === 'added' && !isOpen) {
      cycles.push({
        blockedAt: event.createdAt,
        blockedBy: event.actor,
        unblockedAt: null,
        unblockedBy: null,
      });
    } else if (event.action === 'removed' && isOpen) {
      open.unblockedAt = event.createdAt;
      open.unblockedBy = event.actor;
    }
  }
  const last = cycles.at(-1);
  if (blockedNow && (last === undefined || last.unblockedAt !== null)) {
    cycles.push({ blockedAt: null, blockedBy: null, unblockedAt: null, unblockedBy: null });
  }

  const blockedComments = comments.flatMap((comment) =>
    comment.record?.kind === 'blocked'
      ? [{ at: time(comment.createdAt), reason: comment.record.reason }]
      : [],
  );
  return cycles.map((cycle, index) => {
    const after = index === 0 ? -Infinity : time(cycles[index - 1]?.unblockedAt ?? '');
    const until = cycle.unblockedAt === null ? Infinity : time(cycle.unblockedAt);
    const target = cycle.blockedAt === null ? until : time(cycle.blockedAt);
    let nearest: { at: number; reason: string | null } | null = null;
    for (const comment of blockedComments) {
      if (!(comment.at > after && comment.at <= until)) continue;
      if (nearest === null || Math.abs(comment.at - target) < Math.abs(nearest.at - target)) {
        nearest = comment;
      }
    }
    return { ...cycle, reason: nearest?.reason ?? null };
  });
}

/**
 * Sprint history from the sprint comments, one entry per sprint they mention, plus the sprint
 * milestone the issue is attached to (Not planned: it has no start comment). When a sprint has
 * several comments of a kind, the last one wins (`sprintRecordsByName`).
 */
function sprintHistory(
  comments: readonly TaskComment[],
  milestone: string | null,
  milestones: readonly ForgeMilestone[],
): TaskSprintHistory[] {
  const current = milestone === null ? null : parseSprintName(milestone);
  const byName = sprintRecordsByName(comments, current === null ? [] : [current]);
  return [...byName].map(([title, records]) => ({
    sprint: records.sprint,
    team: records.team,
    milestoneState: milestones.find((candidate) => candidate.title === title)?.state ?? null,
    current: milestone === title,
    start: records.start,
    added: records.added,
    removed: records.removed !== null && milestone !== title,
    closing: records.closing,
    corrupted: records.corrupted,
    notPlanned: !records.planned,
  }));
}

// ---------------------------------------------------------------------------------------------
// Helpers

/** Caches a read in a slot, shared by concurrent callers. A failed read is not cached. */
function memo<T>(
  get: () => Promise<T> | undefined,
  set: (promise: Promise<T> | undefined) => unknown,
  read: () => Promise<T>,
): Promise<T> {
  const cached = get();
  if (cached !== undefined) return cached;
  const promise = read();
  set(promise);
  promise.catch(() => {
    if (get() === promise) set(undefined);
  });
  return promise;
}

/** The `team-not-declared` warning, when the repository declares teams but not the user's. */
function teamWarnings(
  repo: RepoRef,
  teams: readonly string[] | null,
  team: string | null,
): RepoWarning[] {
  if (team === null || teams === null || teams.includes(team)) return [];
  return [
    {
      repo,
      code: 'team-not-declared',
      message: `${describeRepo(repo)} declares the teams ${teams.join(', ')} in .kanbai.yaml, but not your team ${team}: the tasks of its teams are hidden.`,
    },
  ];
}

function refusalWarning(
  repo: RepoRef,
  refusal: Exclude<GetRulesResult, { ok: true }>,
): RepoWarning {
  return { repo, code: refusal.code, message: refusal.message };
}

function otherSprintsWarning(repo: RepoRef, error: unknown): RepoWarning {
  return {
    repo,
    code: 'other-sprints-unreadable',
    message: `The milestones of ${describeRepo(repo)} could not be read: a task in a sprint of another team may be shown as available (${errorMessage(error)}).`,
  };
}

function unreachableWarning(repo: RepoRef, error: unknown): RepoWarning {
  return {
    repo,
    code: 'unreachable',
    message: `${describeRepo(repo)} could not be read: ${errorMessage(error)}`,
  };
}

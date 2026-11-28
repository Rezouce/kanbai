import { DEFAULT_REPO_RULES_YAML, rulesForType, type RepoRules } from '../config/repo-rules.js';
import type { UserConfigStore } from '../config/user-config.js';
import {
  formatIssueBody,
  isBlank,
  rewriteIssueBody,
  validateNewTaskBody,
} from '../domain/issue-body.js';
import {
  READY_LABEL,
  isStoryPointsLabel,
  parsePriorityLabel,
  parseTypeLabel,
  priorityLabel,
  storyPointsLabel,
  typeLabel,
} from '../domain/labels.js';
import { formatStoryPoints } from '../domain/story-points.js';
import { deriveTask, type TaskFacts } from '../domain/task.js';
import {
  DEFAULT_PRIORITY,
  PRIORITIES,
  isStoryPoints,
  type IssueSnapshot,
  type Priority,
  type RepoRef,
  type StoryPoints,
  type TaskRef,
} from '../domain/types.js';
import { ForgeNotFoundError } from '../forge/errors.js';
import type { ForgeClient, IssueUpdate } from '../forge/forge-client.js';
import { syncReadiness, type SyncReadinessResult } from './readiness.js';
import {
  REPO_RULES_FILE,
  sameRepo,
  type ForgeProvider,
  type Refusal,
  type RepoNotFoundRefusal,
  type RepositoryService,
} from './repositories.js';

/** The title is empty or holds only blank characters. */
export type InvalidTitleRefusal = Refusal<'invalid-title', Record<string, never>>;

/** The repository is not in the followed list. */
export type UnknownRepoRefusal = Refusal<'unknown-repo', { readonly repo: RepoRef }>;

/** The repository's `.kanbai.yaml` is missing or invalid: KanbAI cannot check the task. */
export type TaskRulesRefusal = Refusal<
  'invalid-rules',
  {
    readonly repo: RepoRef;
    readonly file: typeof REPO_RULES_FILE;
    readonly errors: readonly string[];
    readonly defaultRules: string;
  }
>;

/** The type is not defined in the repository's `.kanbai.yaml`. */
export type UnknownTypeRefusal = Refusal<
  'unknown-type',
  { readonly type: string; readonly knownTypes: readonly string[] }
>;

/** The Definition of Done has no criterion with text. */
export type DodRequiredRefusal = Refusal<'dod-required', Record<string, never>>;

/** Story points are negative, not a finite number, or too large to be written. */
export type InvalidStoryPointsRefusal = Refusal<
  'invalid-story-points',
  { readonly value: unknown }
>;

/** The priority is not one of `critical`, `high`, `normal`, `low`. */
export type InvalidPriorityRefusal = Refusal<'invalid-priority', { readonly value: unknown }>;

/** The issue does not exist, is a pull/merge request, or the user cannot see it. */
export type TaskNotFoundRefusal = Refusal<'task-not-found', { readonly ref: TaskRef }>;

/** Refusals every write on an existing task can return. */
type TaskAccessRefusal =
  UnknownRepoRefusal | TaskRulesRefusal | RepoNotFoundRefusal | TaskNotFoundRefusal;

/** A task right after a write, with Ready for work brought in line on the forge. */
export interface WrittenTask {
  readonly ref: TaskRef;
  /** The issue as the forge returned it, `ready` label included. */
  readonly issue: IssueSnapshot;
  readonly facts: TaskFacts;
  readonly readiness: SyncReadinessResult;
}

export type TaskWriteResult<R> = { readonly ok: true; readonly task: WrittenTask } | R;

export interface CreateTaskRequest {
  readonly repo: RepoRef;
  readonly title: string;
  /** Type key, defined in the repository's `.kanbai.yaml`. */
  readonly type: string;
  /** Default `normal`. */
  readonly priority?: Priority;
  /** Free Markdown. Default empty. */
  readonly description?: string;
  /** At least one criterion with text. */
  readonly definitionOfDone: readonly string[];
  /** Estimate, written as a `sp:*` label. None when left out. */
  readonly storyPoints?: StoryPoints;
}

export type CreateTaskResult = TaskWriteResult<
  | InvalidTitleRefusal
  | UnknownRepoRefusal
  | TaskRulesRefusal
  | RepoNotFoundRefusal
  | UnknownTypeRefusal
  | DodRequiredRefusal
  | InvalidStoryPointsRefusal
  | InvalidPriorityRefusal
>;

/** Content changes. A field left out is kept as it is on the forge. */
export interface ContentUpdate {
  readonly title?: string;
  readonly description?: string;
  /** Entries as `formatIssueBody` takes them: write `- [x] text` to keep a criterion checked. */
  readonly definitionOfDone?: readonly string[];
}

export type UpdateContentResult = TaskWriteResult<
  TaskAccessRefusal | InvalidTitleRefusal | DodRequiredRefusal
>;
export type SetTypeResult = TaskWriteResult<TaskAccessRefusal | UnknownTypeRefusal>;
export type SetPriorityResult = TaskWriteResult<TaskAccessRefusal | InvalidPriorityRefusal>;
export type SetStoryPointsResult = TaskWriteResult<TaskAccessRefusal | InvalidStoryPointsRefusal>;

export interface TaskWriteServiceOptions {
  readonly config: UserConfigStore;
  readonly repositories: RepositoryService;
  readonly forgeProvider: ForgeProvider;
  /**
   * Called with the repository after each write and the Ready for work sync that follows it, so
   * that cached reads of that repository are dropped (the task read service's `invalidate`).
   */
  readonly invalidate?: (repo: RepoRef) => void;
  /** IANA time zone of the approvals reset comment date. The system time zone when left out. */
  readonly timeZone?: string;
}

/**
 * The only way KanbAI creates tasks, and the writes on their content and labels. Every write is
 * checked first; a business refusal is returned, forge errors are thrown as `ForgeError`. After
 * each write, the repository's cached reads are invalidated and `syncReadiness` runs on the task.
 * Tasks of the active sprint can be edited like any other.
 */
export interface TaskWriteService {
  /**
   * Creates an issue with the template body (`formatIssueBody`) and the labels `type:<key>`,
   * `priority:<p>` and, when story points are given, `sp:<n>`.
   */
  createTask(request: CreateTaskRequest): Promise<CreateTaskResult>;
  /**
   * Changes the title, the description and/or the Definition of Done. The body is written again
   * with the template; sections added on the forge are kept after the Definition of Done. A
   * field equal to what the forge has is not written, so that it does not reset approvals.
   */
  updateContent(ref: TaskRef, update: ContentUpdate): Promise<UpdateContentResult>;
  /** Sets the `type:*` label, removing the other ones. */
  setType(ref: TaskRef, type: string): Promise<SetTypeResult>;
  /** Sets the `priority:*` label, removing the other ones. */
  setPriority(ref: TaskRef, priority: Priority): Promise<SetPriorityResult>;
  /** Sets the `sp:*` label, removing the other ones; null removes the estimate. */
  setStoryPoints(ref: TaskRef, value: StoryPoints | null): Promise<SetStoryPointsResult>;
}

interface RepoAccess {
  readonly ok: true;
  /** The followed repository, spelled as in the configuration. */
  readonly repo: RepoRef;
  readonly client: ForgeClient;
  readonly rules: RepoRules;
}

interface TaskAccess extends RepoAccess {
  readonly ref: TaskRef;
  readonly issue: IssueSnapshot;
}

export function createTaskWriteService(options: TaskWriteServiceOptions): TaskWriteService {
  const { config, repositories, forgeProvider } = options;

  const openRepo = async (
    requested: RepoRef,
  ): Promise<RepoAccess | UnknownRepoRefusal | TaskRulesRefusal | RepoNotFoundRefusal> => {
    const { repos } = await config.read();
    const repo = repos.find((followed) => sameRepo(followed, requested));
    if (repo === undefined) {
      return refusal(
        'unknown-repo',
        `${describeRepo(requested)} is not followed. Follow it first.`,
        { repo: requested },
      );
    }
    const read = await repositories.getRules(repo);
    if (!read.ok) {
      if (read.code === 'repo-not-found') return read;
      return refusal('invalid-rules', `${read.message} KanbAI checks tasks against these rules.`, {
        repo,
        file: REPO_RULES_FILE,
        errors: read.code === 'invalid-rules' ? read.details.errors : [],
        defaultRules: DEFAULT_REPO_RULES_YAML,
      });
    }
    return { ok: true, repo, client: forgeProvider(repo.forge, repo.host), rules: read.rules };
  };

  const openTask = async (requested: TaskRef): Promise<TaskAccess | TaskAccessRefusal> => {
    const access = await openRepo(requested.repo);
    if (!access.ok) return access;
    const ref: TaskRef = { repo: access.repo, number: requested.number };
    try {
      const issue = await access.client.getIssue(access.repo.path, requested.number);
      return { ...access, ref, issue };
    } catch (error) {
      if (error instanceof ForgeNotFoundError) {
        return refusal(
          'task-not-found',
          `${access.repo.path}#${String(requested.number)} is not an issue of ${describeRepo(access.repo)}, or your account cannot see it.`,
          { ref },
        );
      }
      throw error;
    }
  };

  /** Brings Ready for work in line, then invalidates the repository's cached reads. */
  const afterWrite = async (
    access: RepoAccess,
    issue: IssueSnapshot,
  ): Promise<{ readonly ok: true; readonly task: WrittenTask }> => {
    let readiness: SyncReadinessResult;
    try {
      readiness = await syncReadiness(
        access.client,
        access.repo.path,
        issue,
        access.rules,
        options.timeZone === undefined ? {} : { timeZone: options.timeZone },
      );
    } finally {
      // After `syncReadiness`, which writes too (`ready` label, reset comment): a read made in
      // between must not stay cached. Also when it fails, since the write itself went through.
      options.invalidate?.(access.repo);
    }
    const others = issue.labels.filter((label) => label !== READY_LABEL);
    const synced: IssueSnapshot = {
      ...issue,
      labels: readiness.ready ? [...others, READY_LABEL] : others,
    };
    return {
      ok: true,
      task: {
        ref: { repo: access.repo, number: issue.number },
        issue: synced,
        facts: deriveTask(synced, Object.keys(access.rules.types)),
        readiness,
      },
    };
  };

  /**
   * Replaces the labels `isOfKind` matches with `wanted` (none when null). Writes nothing when
   * the issue already has exactly that.
   */
  const replaceLabels = async (
    access: TaskAccess,
    isOfKind: (label: string) => boolean,
    wanted: string | null,
  ): Promise<{ readonly ok: true; readonly task: WrittenTask }> => {
    const { client, repo, issue } = access;
    const toRemove = issue.labels.filter((label) => isOfKind(label) && label !== wanted);
    const toAdd = wanted !== null && !issue.labels.includes(wanted) ? [wanted] : [];
    if (toRemove.length === 0 && toAdd.length === 0) {
      return afterWrite(access, issue);
    }
    if (toRemove.length > 0) await client.removeLabels(repo.path, issue.number, toRemove);
    if (toAdd.length > 0) await client.addLabels(repo.path, issue.number, toAdd);
    return afterWrite(access, await client.getIssue(repo.path, issue.number));
  };

  return {
    async createTask(request) {
      if (isBlank(request.title)) {
        return refusal('invalid-title', 'The title cannot be empty.', {});
      }
      const access = await openRepo(request.repo);
      if (!access.ok) return access;
      const knownTypes = Object.keys(access.rules.types);
      if (rulesForType(access.rules, request.type) === null) {
        return unknownType(request.type, knownTypes, access.repo);
      }
      const priority = request.priority ?? DEFAULT_PRIORITY;
      if (!isPriority(priority)) return invalidPriority(priority);
      const body = {
        description: request.description ?? '',
        definitionOfDone: request.definitionOfDone,
      };
      const [bodyError] = validateNewTaskBody(body);
      if (bodyError !== undefined) return refusal(bodyError.code, bodyError.message, {});
      const labels = [typeLabel(request.type), priorityLabel(priority)];
      if (request.storyPoints !== undefined) {
        const label = storyPointsLabelOf(request.storyPoints);
        if (label === null) return invalidStoryPoints(request.storyPoints);
        labels.push(label);
      }

      const issue = await access.client.createIssue(access.repo.path, {
        title: request.title.trim(),
        body: formatIssueBody(body),
        labels,
      });
      return afterWrite(access, issue);
    },

    async updateContent(ref, update) {
      if (update.title !== undefined && isBlank(update.title)) {
        return refusal('invalid-title', 'The title cannot be empty.', {});
      }
      if (update.definitionOfDone !== undefined) {
        const [bodyError] = validateNewTaskBody({
          description: '',
          definitionOfDone: update.definitionOfDone,
        });
        if (bodyError !== undefined) return refusal(bodyError.code, bodyError.message, {});
      }
      const access = await openTask(ref);
      if (!access.ok) return access;
      const { client, repo, issue } = access;

      const changes: { -readonly [K in keyof IssueUpdate]: IssueUpdate[K] } = {};
      const title = update.title?.trim();
      if (title !== undefined && title !== issue.title) changes.title = title;
      if (update.description !== undefined || update.definitionOfDone !== undefined) {
        const body = rewriteIssueBody(issue.body, {
          ...(update.description === undefined ? {} : { description: update.description }),
          ...(update.definitionOfDone === undefined
            ? {}
            : { definitionOfDone: update.definitionOfDone }),
        });
        // Compared with the current body written the same way, not with the raw body: a body
        // that differs from the template only in form (CRLF line endings, spacing) is unchanged.
        if (body !== rewriteIssueBody(issue.body, {})) changes.body = body;
      }
      if (Object.keys(changes).length === 0) return afterWrite(access, issue);
      return afterWrite(access, await client.updateIssue(repo.path, issue.number, changes));
    },

    async setType(ref, type) {
      const access = await openTask(ref);
      if (!access.ok) return access;
      if (rulesForType(access.rules, type) === null) {
        return unknownType(type, Object.keys(access.rules.types), access.repo);
      }
      return replaceLabels(access, (label) => parseTypeLabel(label) !== null, typeLabel(type));
    },

    async setPriority(ref, priority) {
      if (!isPriority(priority)) return invalidPriority(priority);
      const access = await openTask(ref);
      if (!access.ok) return access;
      return replaceLabels(
        access,
        (label) => parsePriorityLabel(label) !== null,
        priorityLabel(priority),
      );
    },

    async setStoryPoints(ref, value) {
      const label = value === null ? null : storyPointsLabelOf(value);
      if (value !== null && label === null) return invalidStoryPoints(value);
      const access = await openTask(ref);
      if (!access.ok) return access;
      return replaceLabels(access, isStoryPointsLabel, label);
    },
  };
}

/** The `sp:*` label of `value`, null when it is not a valid story points value. */
function storyPointsLabelOf(value: unknown): string | null {
  if (!isStoryPoints(value)) return null;
  try {
    formatStoryPoints(value);
    return storyPointsLabel(value);
  } catch {
    return null;
  }
}

function isPriority(value: unknown): value is Priority {
  return PRIORITIES.some((priority) => priority === value);
}

function unknownType(type: string, knownTypes: readonly string[], repo: RepoRef) {
  return refusal(
    'unknown-type',
    `The type "${type}" is not defined in the ${REPO_RULES_FILE} of ${describeRepo(repo)}. Known types: ${knownTypes.join(', ')}.`,
    { type, knownTypes },
  );
}

function invalidPriority(value: unknown) {
  return refusal(
    'invalid-priority',
    `Invalid priority "${String(value)}": expected ${PRIORITIES.join(', ')}.`,
    { value },
  );
}

function invalidStoryPoints(value: unknown) {
  return refusal(
    'invalid-story-points',
    `Invalid story points "${String(value)}": expected a number greater than or equal to 0.`,
    { value },
  );
}

function refusal<const Code extends string, const Details>(
  code: Code,
  message: string,
  details: Details,
): Refusal<Code, Details> {
  return { ok: false, code, message, details };
}

function describeRepo(repo: RepoRef): string {
  return `${repo.host}/${repo.path}`;
}

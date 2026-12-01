import { rulesForType, rulesTeams } from '../config/repo-rules.js';
import { userTeam } from '../config/user-config.js';
import {
  formatIssueBody,
  isBlank,
  rewriteIssueBody,
  validateNewTaskBody,
} from '../domain/issue-body.js';
import {
  isStoryPointsLabel,
  parsePriorityLabel,
  parseTeamLabel,
  parseTypeLabel,
  priorityLabel,
  storyPointsLabel,
  teamLabel,
  typeLabel,
} from '../domain/labels.js';
import { formatStoryPoints } from '../domain/story-points.js';
import {
  DEFAULT_PRIORITY,
  PRIORITIES,
  isStoryPoints,
  type Priority,
  type RepoRef,
  type StoryPoints,
  type TaskRef,
} from '../domain/types.js';
import type { IssueUpdate } from '../forge/forge-client.js';
import { REPO_RULES_FILE, type Refusal, type RepoNotFoundRefusal } from './repositories.js';
import {
  createTaskAccessor,
  describeRepo,
  refusal,
  type TaskAccess,
  type TaskAccessOptions,
  type TaskAccessRefusal,
  type TaskRulesRefusal,
  type TaskWriteResult,
  type TaskWritten,
  type UnknownRepoRefusal,
} from './task-access.js';

/** The title is empty or holds only blank characters. */
export type InvalidTitleRefusal = Refusal<'invalid-title', Record<string, never>>;

/** The type is not defined in the repository's `.kanbai.yaml`. */
export type UnknownTypeRefusal = Refusal<
  'unknown-type',
  { readonly type: string; readonly knownTypes: readonly string[] }
>;

/** The team is not declared in the repository's `.kanbai.yaml` (or it declares no team). */
export type UnknownTeamRefusal = Refusal<
  'unknown-team',
  { readonly team: string; readonly knownTeams: readonly string[] }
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
  /**
   * Team key, declared in the `teams` of the repository's `.kanbai.yaml`. Default: the user's
   * team when the repository declares it, else none.
   */
  readonly team?: string;
}

export type CreateTaskResult = TaskWriteResult<
  | InvalidTitleRefusal
  | UnknownRepoRefusal
  | TaskRulesRefusal
  | RepoNotFoundRefusal
  | UnknownTypeRefusal
  | UnknownTeamRefusal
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
export type SetTeamResult = TaskWriteResult<TaskAccessRefusal | UnknownTeamRefusal>;
export type SetPriorityResult = TaskWriteResult<TaskAccessRefusal | InvalidPriorityRefusal>;
export type SetStoryPointsResult = TaskWriteResult<TaskAccessRefusal | InvalidStoryPointsRefusal>;

export type TaskWriteServiceOptions = TaskAccessOptions;

/**
 * The only way KanbAI creates tasks, and the writes on their content and labels. Every write is
 * checked first; a business refusal is returned, forge errors are thrown as `ForgeError`. After
 * each write, the repository's cached reads are invalidated and the task is read again with
 * `TaskReadService.getTask`, which runs `syncReadiness` on it.
 * Tasks of the active sprint can be edited like any other.
 */
export interface TaskWriteService {
  /**
   * Creates an issue with the template body (`formatIssueBody`) and the labels `type:<key>`,
   * `priority:<p>`, `team:<key>` in a repository with teams (the user's team by default), and,
   * when story points are given, `sp:<n>`.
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
  /** Sets the `team:*` label, removing the other ones. The repository must declare the team. */
  setTeam(ref: TaskRef, team: string): Promise<SetTeamResult>;
  /** Sets the `priority:*` label, removing the other ones. */
  setPriority(ref: TaskRef, priority: Priority): Promise<SetPriorityResult>;
  /** Sets the `sp:*` label, removing the other ones; null removes the estimate. */
  setStoryPoints(ref: TaskRef, value: StoryPoints | null): Promise<SetStoryPointsResult>;
}

export function createTaskWriteService(options: TaskWriteServiceOptions): TaskWriteService {
  const { openRepo, openTask, afterWrite } = createTaskAccessor(options);

  /**
   * Replaces the labels `isOfKind` matches with `wanted` (none when null). Writes nothing when
   * the issue already has exactly that.
   */
  const replaceLabels = async (
    access: TaskAccess,
    isOfKind: (label: string) => boolean,
    wanted: string | null,
  ): Promise<TaskWritten> => {
    const { client, repo, issue } = access;
    const toRemove = issue.labels.filter((label) => isOfKind(label) && label !== wanted);
    const toAdd = wanted !== null && !issue.labels.includes(wanted) ? [wanted] : [];
    if (toRemove.length === 0 && toAdd.length === 0) {
      return afterWrite(access, issue.number);
    }
    if (toRemove.length > 0) await client.removeLabels(repo.path, issue.number, toRemove);
    if (toAdd.length > 0) await client.addLabels(repo.path, issue.number, toAdd);
    return afterWrite(access, issue.number);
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
      const knownTeams = rulesTeams(access.rules) ?? [];
      let team: string | null = null;
      if (request.team !== undefined) {
        if (!knownTeams.includes(request.team)) {
          return unknownTeam(request.team, knownTeams, access.repo);
        }
        team = request.team;
      } else {
        const mine = userTeam(await options.config.read());
        if (mine !== null && knownTeams.includes(mine)) team = mine;
      }
      const priority = request.priority ?? DEFAULT_PRIORITY;
      if (!isPriority(priority)) return invalidPriority(priority);
      const body = {
        description: request.description ?? '',
        definitionOfDone: request.definitionOfDone,
      };
      // The Definition of Done may come later: without it the task is not Ready.
      const labels = [typeLabel(request.type), priorityLabel(priority)];
      if (team !== null) labels.push(teamLabel(team));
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
      return afterWrite(access, issue.number);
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
      if (Object.keys(changes).length === 0) return afterWrite(access, issue.number);
      await client.updateIssue(repo.path, issue.number, changes);
      return afterWrite(access, issue.number);
    },

    async setType(ref, type) {
      const access = await openTask(ref);
      if (!access.ok) return access;
      if (rulesForType(access.rules, type) === null) {
        return unknownType(type, Object.keys(access.rules.types), access.repo);
      }
      return replaceLabels(access, (label) => parseTypeLabel(label) !== null, typeLabel(type));
    },

    async setTeam(ref, team) {
      const access = await openTask(ref);
      if (!access.ok) return access;
      const knownTeams = rulesTeams(access.rules) ?? [];
      if (!knownTeams.includes(team)) return unknownTeam(team, knownTeams, access.repo);
      return replaceLabels(access, (label) => parseTeamLabel(label) !== null, teamLabel(team));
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

function unknownTeam(team: string, knownTeams: readonly string[], repo: RepoRef) {
  return refusal(
    'unknown-team',
    knownTeams.length === 0
      ? `The ${REPO_RULES_FILE} of ${describeRepo(repo)} declares no team.`
      : `The team "${team}" is not declared in the ${REPO_RULES_FILE} of ${describeRepo(repo)}. Known teams: ${knownTeams.join(', ')}.`,
    { team, knownTeams },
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

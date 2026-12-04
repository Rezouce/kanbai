import { rulesForType, rulesTeams } from '../config/repo-rules.js';
import { userTeam } from '../config/user-config.js';
import {
  closeOpenBlock,
  formatIssueBody,
  isBlank,
  parseIssueBody,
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
  type ForgeKind,
  type Priority,
  type RepoRef,
  type StoryPoints,
  type TaskRef,
} from '../domain/types.js';
import type { ForgeUpload, IssueUpdate, NewUpload } from '../forge/forge-client.js';
import { ensureStoryPointsLabel } from './labels.js';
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

/** The repository's forge has no API to upload files (GitHub). */
export type UploadsUnsupportedRefusal = Refusal<
  'uploads-unsupported',
  { readonly repo: RepoRef; readonly forge: ForgeKind }
>;

/** The file has no name, or no content. */
export type InvalidFileRefusal = Refusal<
  'invalid-file',
  { readonly name: string; readonly size: number }
>;

/** The file is larger than `MAX_UPLOAD_BYTES`. */
export type FileTooLargeRefusal = Refusal<
  'file-too-large',
  { readonly name: string; readonly size: number; readonly maxSize: number }
>;

/**
 * Largest file KanbAI uploads: 100 MB, the limit of gitlab.com. A self-managed GitLab may set a
 * lower one, and then refuses the file itself.
 */
export const MAX_UPLOAD_BYTES = 100 * 1024 * 1024;

export type UploadFileResult =
  | { readonly ok: true; readonly file: ForgeUpload }
  | UnknownRepoRefusal
  | TaskRulesRefusal
  | RepoNotFoundRefusal
  | UploadsUnsupportedRefusal
  | InvalidFileRefusal
  | FileTooLargeRefusal;

export type AttachFileResult =
  | (TaskWritten & { readonly file: ForgeUpload })
  | TaskAccessRefusal
  | UploadsUnsupportedRefusal
  | InvalidFileRefusal
  | FileTooLargeRefusal;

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
  /**
   * Stores a file in the repository's uploads on the forge (GitLab only: GitHub has no API for
   * it) and returns the Markdown that links it. No issue changes: the caller puts the Markdown in
   * a description, before or after the issue exists.
   */
  uploadFile(repo: RepoRef, file: NewUpload): Promise<UploadFileResult>;
  /**
   * Uploads a file like `uploadFile`, then adds its Markdown at the end of the task's
   * description, in a paragraph of its own. A content change: it resets the approvals.
   */
  attachFile(ref: TaskRef, file: NewUpload): Promise<AttachFileResult>;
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

  const checkFile = (file: NewUpload) => checkUpload(file.name, file.content.byteLength);

  const uploadsUnsupported = (repo: RepoRef) =>
    refusal(
      'uploads-unsupported',
      `${repo.forge === 'github' ? 'GitHub' : 'This forge'} has no API to upload files: add them to the issue on ${repo.host}, by dragging them into its description.`,
      { repo, forge: repo.forge },
    );

  return {
    async uploadFile(repo, file) {
      const invalid = checkFile(file);
      if (invalid !== null) return invalid;
      const access = await openRepo(repo);
      if (!access.ok) return access;
      if (!access.client.supportsUploads) return uploadsUnsupported(access.repo);
      const uploaded = await access.client.uploadFile(access.repo.path, file);
      return { ok: true, file: uploaded };
    },

    async attachFile(ref, file) {
      const invalid = checkFile(file);
      if (invalid !== null) return invalid;
      const access = await openTask(ref);
      if (!access.ok) return access;
      const { client, repo, issue } = access;
      if (!client.supportsUploads) return uploadsUnsupported(repo);
      const uploaded = await client.uploadFile(repo.path, file);
      const { description } = parseIssueBody(issue.body);
      await client.updateIssue(repo.path, issue.number, {
        body: rewriteIssueBody(issue.body, {
          description: isBlank(description)
            ? uploaded.markdown
            : `${closeOpenBlock(description)}

${uploaded.markdown}`,
        }),
      });
      return { ...(await afterWrite(access, issue.number)), file: uploaded };
    },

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
        // Created as a managed label, or refused when GitHub has it under another case.
        labels.push(
          await ensureStoryPointsLabel(access.client, access.repo.path, request.storyPoints),
        );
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
      // Created as a managed label, or refused when GitHub has it under another case.
      if (value !== null && label !== null && !access.issue.labels.includes(label)) {
        await ensureStoryPointsLabel(access.client, access.repo.path, value);
      }
      return replaceLabels(access, isStoryPointsLabel, label);
    },
  };
}

/**
 * Refusal of a file KanbAI does not send to the forge (no name, empty, over `MAX_UPLOAD_BYTES`),
 * null when it can be sent. The CLI checks the size of a file this way before reading it.
 */
export function checkUpload(
  name: string,
  size: number,
): InvalidFileRefusal | FileTooLargeRefusal | null {
  if (isBlank(name) || size === 0) {
    return refusal(
      'invalid-file',
      isBlank(name) ? 'The file has no name.' : `The file "${name}" is empty.`,
      { name, size },
    );
  }
  if (size > MAX_UPLOAD_BYTES) {
    return refusal(
      'file-too-large',
      `The file "${name}" is ${formatMegabytes(size)}: files are limited to ${formatMegabytes(MAX_UPLOAD_BYTES)}.`,
      { name, size, maxSize: MAX_UPLOAD_BYTES },
    );
  }
  return null;
}

/** `2.5 MB`: a size in megabytes of 1024 × 1024 bytes, one decimal at most. */
function formatMegabytes(bytes: number): string {
  return `${String(Math.round((bytes / (1024 * 1024)) * 10) / 10)} MB`;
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

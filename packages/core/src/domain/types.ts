/** Forge kinds KanbAI talks to. */
export const FORGE_KINDS = ['github', 'gitlab'] as const;
export type ForgeKind = (typeof FORGE_KINDS)[number];

/** A followed repository: forge kind, host (`github.com`, `gitlab.example.com`) and path (`acme/api`, `group/sub/web`). */
export interface RepoRef {
  readonly forge: ForgeKind;
  readonly host: string;
  readonly path: string;
}

/** A task, that is an issue of a followed repository. */
export interface TaskRef {
  readonly repo: RepoRef;
  readonly number: number;
}

/** Task status, derived from the issue state and labels. */
export const STATUSES = ['todo', 'in-progress', 'done', 'abandoned'] as const;
export type Status = (typeof STATUSES)[number];

/** Statuses of open tasks: the backlog has no Done or Abandoned task. */
export const BACKLOG_STATUSES = ['todo', 'in-progress'] as const satisfies readonly Status[];

/** Task priorities, most urgent first. */
export const PRIORITIES = ['critical', 'high', 'normal', 'low'] as const;
export type Priority = (typeof PRIORITIES)[number];

/** Priority of an issue without `priority:*` label. */
export const DEFAULT_PRIORITY: Priority = 'normal';

/** Story points: a non-negative finite number. Check values with `isStoryPoints`. */
export type StoryPoints = number;

/** Whether `value` is a valid story points value: a non-negative finite number. */
export function isStoryPoints(value: unknown): value is StoryPoints {
  return typeof value === 'number' && Number.isFinite(value) && value >= 0;
}

/** A user as the forge returns it. `name` is the display name, null when the user has none. */
export interface ForgeUser {
  readonly login: string;
  readonly name: string | null;
  readonly avatarUrl: string;
}

/** The raw facts a forge adapter returns for an issue. Timestamps are ISO 8601 strings. */
export interface IssueSnapshot {
  readonly number: number;
  readonly title: string;
  readonly body: string;
  readonly state: 'open' | 'closed';
  readonly labels: readonly string[];
  readonly assignees: readonly ForgeUser[];
  readonly authorLogin: string;
  readonly createdAt: string;
  readonly updatedAt: string;
  /** Title of the issue milestone, null when it has none. */
  readonly milestone: string | null;
  readonly webUrl: string;
  /**
   * Where the browser opens the files dragged into the issue, null when the forge has no such
   * place (GitHub). GitLab writes them `/uploads/<secret>/<file>` in the Markdown and serves them
   * at `<uploadsUrl>/uploads/<secret>/<file>`, with `uploadsUrl` `https://<host>/-/project/<id>`.
   */
  readonly uploadsUrl: string | null;
  /**
   * Number of 👍 of the issue as the forge lists it with the issue, null when the forge did not
   * say. Zero lets readiness skip reading the reactions and the content changes.
   */
  readonly approvalReactionCount: number | null;
}

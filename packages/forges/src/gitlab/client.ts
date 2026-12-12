import {
  createLimiter,
  ForgeError,
  ForgeNotFoundError,
  ForgeUnknownAssigneeError,
  mergeLinkedChangeRequests,
  type ForgeClient,
  type ForgeComment,
  type ForgeLabel,
  type ForgeLabelEvent,
  type ForgeMilestone,
  type ForgeOpenChangeRequest,
  type ForgeRepository,
  type ForgeStateEvent,
  type ForgeUser,
  type IssueSnapshot,
  type IssueWithComments,
  type LinkedChangeRequestRead,
  type RepoBacklogBundle,
  type RepoBatchItem,
  type RepoRulesRead,
  type RepoSprintBoardBundle,
  type TaskDetailBundle,
} from '@kanbai/core';
import { z } from 'zod';
import { normalizeHost, resolveHost } from '../auth/host.js';
import { getToken as defaultGetToken } from '../auth/token.js';
import type { RetryOptions } from '../retry.js';
import { GitLabHttp, type FetchLike } from './http.js';
import {
  closingIssueSchema,
  glGqlBacklogBundleSchema,
  glGqlBacklogProjectSchema,
  glGqlMilestonesOnlyProjectSchema,
  glGqlSprintBoardBundleSchema,
  glGqlSprintBoardProjectSchema,
  glGqlTaskBundleSchema,
  issueSchema,
  labelEventSchema,
  labelSchema,
  mergeRequestApprovalsSchema,
  mergeRequestSchema,
  milestoneSchema,
  noteSchema,
  openMergeRequestSchema,
  projectSchema,
  stateEventSchema,
  uploadSchema,
  userSchema,
  type GitLabGqlIssue,
  type GitLabGqlMilestone,
  type GitLabGqlNote,
  type GitLabIssue,
  type GitLabMergeRequest,
  type GitLabMilestone,
  type GitLabNote,
  type GitLabUser,
} from './schemas.js';

export interface GitLabClientOptions {
  /** `gitlab.com` or a self-managed host (`gitlab.example.com`, with a port if needed). */
  readonly host: string;
  /** Returns the token. Default: `KANBAI_TOKEN_<HOST>`, else `glab`. */
  readonly getToken?: () => Promise<string>;
  /** Default: the global `fetch`. */
  readonly fetch?: FetchLike;
  /** Retries of transient errors (rate limits, 502, 503). Default: 3 attempts. */
  readonly retry?: RetryOptions;
}

/** Project id in a GitLab URL: the URL-encoded path (`group%2Fsub%2Fweb`). */
export function projectId(path: string): string {
  return encodeURIComponent(path);
}

/** Separates the issue number and the note id in a comment id (`12:3456`). */
const COMMENT_ID_SEPARATOR = ':';

/**
 * Whether a merge request has the approvals it needs to be merged. With approval rules
 * (Premium, Ultimate), GitLab says it in `approved`. Without rules (Free, or a paid tier
 * without rules), one approval is enough: `approved` is not trusted there, as a paid tier
 * without rules may count a merge request nobody approved as approved.
 */
function mergeable(required: number, approved: boolean, approvedBy: readonly string[]): boolean {
  return required > 0 ? approved : approvedBy.length > 0;
}

/** Merge request approvals read at the same time on one host, every repository included. */
const PER_REQUEST_CONCURRENCY = 4;

const byTime = (a: { createdAt: string }, b: { createdAt: string }): number =>
  Date.parse(a.createdAt) - Date.parse(b.createdAt);

const GL_GQL_ISSUE_FIELDS = `
  iid
  title
  description
  state
  createdAt
  updatedAt
  webUrl
  author { username }
  milestone { title groupMilestone }
  labels { nodes { title } }
  assignees { nodes { username name avatarUrl } }
`;

const GL_GQL_NOTE_FIELDS = `
  id
  system
  author { username }
  body
  createdAt
  updatedAt
`;

const GL_GQL_MILESTONE_FIELDS = `
  title
  state
  description
  startDate
  dueDate
`;

const GL_TASK_DETAIL_BUNDLE_QUERY = `query GitLabTaskDetailBundle(
  $fullPath: ID!
  $iid: String!
  $rulesPaths: [String!]!
  $includeRules: Boolean!
  $includeLabels: Boolean!
) {
  project(fullPath: $fullPath) {
    id
    fullPath
    webUrl
    repository {
      rootRef
      blobs(paths: $rulesPaths) @include(if: $includeRules) { nodes { rawBlob } }
    }
    labels(first: 100) @include(if: $includeLabels) {
      pageInfo { hasNextPage endCursor }
      nodes { title color description }
    }
    milestones(first: 100, includeAncestors: false) {
      pageInfo { hasNextPage endCursor }
      nodes { ${GL_GQL_MILESTONE_FIELDS} }
    }
    issue(iid: $iid) {
      ${GL_GQL_ISSUE_FIELDS}
      notes(first: 100) {
        pageInfo { hasNextPage endCursor }
        nodes { ${GL_GQL_NOTE_FIELDS} }
      }
    }
  }
}`;

const GL_BACKLOG_FIELDS = `
  id
  fullPath
  webUrl
  repository {
    rootRef
    blobs(paths: $rulesPaths) { nodes { rawBlob } }
  }
  labels(first: 100) @include(if: $includeLabels) {
    pageInfo { hasNextPage endCursor }
    nodes { title color description }
  }
  milestones(first: 100, includeAncestors: false) @include(if: $includeMilestones) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GL_GQL_MILESTONE_FIELDS} }
  }
  openIssues: issues(state: opened, first: 100) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GL_GQL_ISSUE_FIELDS} }
  }
`;

const GL_REPO_BACKLOG_QUERY = `query GitLabRepoBacklog(
  $fullPath: ID!
  $rulesPaths: [String!]!
  $includeLabels: Boolean!
  $includeMilestones: Boolean!
) {
  project(fullPath: $fullPath) {
    ${GL_BACKLOG_FIELDS}
  }
}`;

const GL_SPRINT_BOARD_FIELDS = `
  id
  fullPath
  webUrl
  repository {
    rootRef
    blobs(paths: $rulesPaths) { nodes { rawBlob } }
  }
  labels(first: 100) @include(if: $includeLabels) {
    pageInfo { hasNextPage endCursor }
    nodes { title color description }
  }
  milestones(first: 100, includeAncestors: false) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GL_GQL_MILESTONE_FIELDS} }
  }
  sprintIssues: issues(milestoneWildcardId: ANY, first: 100) {
    pageInfo { hasNextPage endCursor }
    nodes {
      ${GL_GQL_ISSUE_FIELDS}
      notes(first: 100) {
        pageInfo { hasNextPage endCursor }
        nodes { ${GL_GQL_NOTE_FIELDS} }
      }
    }
  }
`;

/** Max projects combined into one GitLab GraphQL batch query. */
const GL_MULTI_REPO_BATCH_SIZE = 5;

const GL_RULES_FIELDS = `
  id
  fullPath
  webUrl
  repository {
    rootRef
    blobs(paths: $rulesPaths) { nodes { rawBlob } }
  }
`;

const GL_MILESTONES_ONLY_FIELDS = `
  milestones(first: 100, includeAncestors: false) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GL_GQL_MILESTONE_FIELDS} }
  }
`;

const glGqlRulesOnlyProjectSchema = z.object({
  id: z.string(),
  fullPath: z.string(),
  webUrl: z.string(),
  repository: z
    .object({
      rootRef: z.string().nullish(),
      blobs: z.object({ nodes: z.array(z.object({ rawBlob: z.string().nullish() })) }).optional(),
    })
    .nullish(),
});

function glChunk<T>(items: readonly T[], size: number): T[][] {
  const out: T[][] = [];
  for (let i = 0; i < items.length; i += size) out.push(items.slice(i, i + size));
  return out;
}

const GL_REPO_SPRINT_BOARD_QUERY = `query GitLabRepoSprintBoard(
  $fullPath: ID!
  $rulesPaths: [String!]!
  $includeLabels: Boolean!
) {
  project(fullPath: $fullPath) {
    ${GL_SPRINT_BOARD_FIELDS}
  }
}`;

function parseGidNumber(gid: string): number {
  const match = /(\d+)$/.exec(gid);
  return match ? Number(match[1]) : 0;
}

/**
 * `ForgeClient` for GitLab (gitlab.com and self-managed), REST API v4, Free tier features only.
 * Issues are numbered by their `iid`.
 */
export function createGitLabClient(options: GitLabClientOptions): ForgeClient {
  const host = normalizeHost(options.host);
  const http = new GitLabHttp({
    host,
    baseUrl: resolveHost('gitlab', host).restBaseUrl,
    getToken: options.getToken ?? (() => defaultGetToken('gitlab', host)),
    fetch: options.fetch ?? ((input, init) => fetch(input, init)),
    ...(options.retry === undefined ? {} : { retry: options.retry }),
  });

  // Reads made once per merge request (approvals, closed issues), of every repository of the host,
  // share one limit.
  const perRequestLimit = createLimiter(PER_REQUEST_CONCURRENCY);
  // Login → user id, for assignees. Users do not change ids, so the cache lives with the client.
  const userIds = new Map<string, Promise<number>>();
  // Concurrent `GET /projects/:id` calls (`getRepository` + `readFile`) share one HTTP request.
  const projectReads = new Map<string, Promise<z.output<typeof projectSchema>>>();
  const readProject = (path: string): Promise<z.output<typeof projectSchema>> => {
    const key = path.toLowerCase();
    const existing = projectReads.get(key);
    if (existing !== undefined) return existing;
    const read = http.json('GET', project(path), projectSchema).finally(() => {
      if (projectReads.get(key) === read) projectReads.delete(key);
    });
    projectReads.set(key, read);
    return read;
  };

  const project = (path: string): string => `/projects/${projectId(path)}`;
  const issuePath = (path: string, number: number): string =>
    `${project(path)}/issues/${String(number)}`;

  const notFound = (message: string): ForgeNotFoundError =>
    new ForgeNotFoundError(message, http.context(404));

  function userOf(user: GitLabUser): ForgeUser {
    return { login: user.username, name: user.name ?? null, avatarUrl: user.avatar_url ?? '' };
  }

  /**
   * Where the browser opens the uploads of a project: GitLab writes them `/uploads/…` in the
   * Markdown and serves them under `/-/project/<id>`; the project-path URL answers 404.
   */
  const uploadsUrl = (projectNumber: number): string =>
    `https://${host}/-/project/${String(projectNumber)}`;

  function snapshot(issue: GitLabIssue): IssueSnapshot {
    return {
      number: issue.iid,
      title: issue.title,
      body: issue.description ?? '',
      state: issue.state === 'opened' ? 'open' : 'closed',
      labels: [...issue.labels],
      // Kept in API order: the task model uses the first one and flags the others.
      assignees: (issue.assignees ?? []).map(userOf),
      authorLogin: issue.author.username,
      createdAt: issue.created_at,
      updatedAt: issue.updated_at,
      milestone: issue.milestone?.title ?? null,
      webUrl: issue.web_url,
      uploadsUrl: uploadsUrl(issue.project_id),
    };
  }

  function commentOf(number: number, note: GitLabNote): ForgeComment {
    return {
      id: `${String(number)}${COMMENT_ID_SEPARATOR}${String(note.id)}`,
      author: note.author.username,
      body: note.body,
      createdAt: note.created_at,
      updatedAt: note.updated_at,
    };
  }

  function milestoneOf(milestone: GitLabMilestone): ForgeMilestone {
    return {
      title: milestone.title,
      state: milestone.state === 'active' ? 'open' : 'closed',
      description: milestone.description ?? '',
      ...(milestone.start_date ? { startDate: milestone.start_date } : {}),
      ...(milestone.due_date ? { dueDate: milestone.due_date } : {}),
    };
  }

  function parseCommentId(commentId: string): { number: number; noteId: number } | null {
    const match = /^(\d+):(\d+)$/.exec(commentId);
    if (!match) return null;
    return { number: Number(match[1]), noteId: Number(match[2]) };
  }

  async function userId(login: string): Promise<number> {
    let id = userIds.get(login);
    if (id === undefined) {
      id = http
        .json('GET', '/users', z.array(userSchema), { query: { username: login } })
        .then((users) => {
          // GitLab usernames are case-insensitive, and so is this search.
          const wanted = login.toLowerCase();
          const user = users.find((candidate) => candidate.username.toLowerCase() === wanted);
          if (!user) {
            throw new ForgeUnknownAssigneeError(
              login,
              `${login} cannot be assigned: no such user on GitLab at ${host}.`,
              http.context(404),
            );
          }
          return user.id;
        });
      userIds.set(login, id);
      id.catch(() => {
        if (userIds.get(login) === id) userIds.delete(login);
      });
    }
    return id;
  }

  /**
   * The project milestone titled `title`, looked up afresh, never from a cache: a cached id may
   * now belong to a renamed milestone, and a write with it would change the wrong milestone (or
   * attach an issue to it) before any check could notice. Group milestones are not supported (see
   * docs/forge-conventions.md): when only a milestone of a parent group has that title, the error
   * says so.
   */
  async function projectMilestone(path: string, title: string): Promise<GitLabMilestone> {
    const matching = await http.all(`${project(path)}/milestones`, milestoneSchema, { title });
    const milestone = matching.find((candidate) => candidate.title === title);
    if (milestone) return milestone;
    if (await groupMilestoneHolds(path, title)) {
      throw notFound(
        `Milestone "${title}" of ${path} on GitLab at ${host} belongs to a parent group: KanbAI only uses project milestones. Rename the group milestone to free the title.`,
      );
    }
    throw notFound(`Milestone "${title}" not found in ${path} on GitLab at ${host}.`);
  }

  /** Whether a milestone of a parent group of `path` is titled `title`. */
  async function groupMilestoneHolds(path: string, title: string): Promise<boolean> {
    const inherited = await http.all(`${project(path)}/milestones`, milestoneSchema, {
      title,
      include_ancestors: 'true',
    });
    return inherited.some(
      (candidate) =>
        candidate.title === title &&
        candidate.group_id !== undefined &&
        candidate.group_id !== null,
    );
  }

  async function issueNotes(path: string, number: number): Promise<GitLabNote[]> {
    return http.all(`${issuePath(path, number)}/notes`, noteSchema, {
      sort: 'asc',
      order_by: 'created_at',
    });
  }

  async function labelEvents(path: string, number: number): Promise<ForgeLabelEvent[]> {
    const events = await http.all(
      `${issuePath(path, number)}/resource_label_events`,
      labelEventSchema,
    );
    return events
      .flatMap((event): ForgeLabelEvent[] =>
        // A deleted label leaves an event without label: nothing to report on.
        event.label
          ? [
              {
                label: event.label.name,
                action: event.action === 'add' ? 'added' : 'removed',
                actor: event.user?.username ?? '',
                createdAt: event.created_at,
              },
            ]
          : [],
      )
      .sort(byTime);
  }

  async function putIssue(path: string, number: number, body: object): Promise<GitLabIssue> {
    return http.json('PUT', issuePath(path, number), issueSchema, { body });
  }

  function glGqlIssueOf(projectNumber: number, issue: GitLabGqlIssue): IssueSnapshot {
    const milestone =
      issue.milestone && issue.milestone.groupMilestone !== true ? issue.milestone.title : null;
    return {
      number: Number(issue.iid),
      title: issue.title,
      body: issue.description ?? '',
      state: issue.state === 'opened' ? 'open' : 'closed',
      labels: issue.labels.nodes.map((l) => l.title),
      assignees: issue.assignees.nodes.map((u) => ({
        login: u.username,
        name: u.name ?? null,
        avatarUrl: u.avatarUrl ?? '',
      })),
      authorLogin: issue.author.username,
      createdAt: issue.createdAt,
      updatedAt: issue.updatedAt,
      milestone,
      webUrl: issue.webUrl,
      uploadsUrl: uploadsUrl(projectNumber),
    };
  }

  function glGqlNotesOf(number: number, notes: readonly GitLabGqlNote[]): ForgeComment[] {
    return notes
      .filter((note) => !note.system)
      .map((note) => ({
        id: `${String(number)}${COMMENT_ID_SEPARATOR}${String(parseGidNumber(note.id))}`,
        author: note.author.username,
        body: note.body,
        createdAt: note.createdAt,
        updatedAt: note.updatedAt,
      }))
      .sort(byTime);
  }

  function glGqlMilestoneOf(milestone: GitLabGqlMilestone): ForgeMilestone {
    return {
      title: milestone.title,
      state: milestone.state === 'active' ? 'open' : 'closed',
      description: milestone.description ?? '',
      ...(milestone.startDate ? { startDate: milestone.startDate } : {}),
      ...(milestone.dueDate ? { dueDate: milestone.dueDate } : {}),
    };
  }

  function glGqlRepoOf(projectData: {
    readonly fullPath: string;
    readonly webUrl: string;
    readonly repository?: { readonly rootRef?: string | null | undefined } | null | undefined;
  }): ForgeRepository {
    return {
      path: projectData.fullPath,
      defaultBranch: projectData.repository?.rootRef ?? '',
      webUrl: projectData.webUrl,
    };
  }

  const client: ForgeClient = {
    forge: 'gitlab',
    host,
    supportsUploads: true,

    async getCurrentUser() {
      return userOf(await http.json('GET', '/user', userSchema));
    },

    async getRepository(path) {
      const repo = await readProject(path);
      return {
        path: repo.path_with_namespace,
        defaultBranch: repo.default_branch ?? '',
        webUrl: repo.web_url,
      };
    },

    async readFile(path, filePath) {
      const repo = await readProject(path);
      // An empty repository has no default branch, hence no file.
      if (!repo.default_branch) return null;
      return http.textOrNull(
        `${project(path)}/repository/files/${encodeURIComponent(filePath)}/raw`,
        { ref: repo.default_branch },
      );
    },

    async listOpenIssues(path) {
      const issues = await http.all(`${project(path)}/issues`, issueSchema, { state: 'opened' });
      return issues.map(snapshot);
    },

    async getIssue(path, number) {
      return snapshot(await http.json('GET', issuePath(path, number), issueSchema));
    },

    async listIssuesByMilestone(path, milestoneTitle) {
      const issues = await http.all(`${project(path)}/issues`, issueSchema, {
        state: 'all',
        milestone: milestoneTitle,
      });
      // GitLab filters by title, so the list may hold issues of a parent group's milestone with
      // that title: not the repository's milestone.
      return issues
        .filter((issue) => issue.milestone?.title === milestoneTitle && !issue.milestone.group_id)
        .map(snapshot);
    },

    async createIssue(path, issue) {
      const body: Record<string, unknown> = {
        title: issue.title,
        description: issue.body,
        labels: issue.labels.join(','),
      };
      if (issue.assignee !== undefined) body['assignee_ids'] = [await userId(issue.assignee)];
      return snapshot(await http.json('POST', `${project(path)}/issues`, issueSchema, { body }));
    },

    async updateIssue(path, number, update) {
      // `closeAsNotPlanned` has no GitLab equivalent: the `abandoned` label carries the meaning.
      const body: Record<string, unknown> = {};
      if (update.title !== undefined) body['title'] = update.title;
      if (update.body !== undefined) body['description'] = update.body;
      if (update.state !== undefined) {
        body['state_event'] = update.state === 'closed' ? 'close' : 'reopen';
      }
      // GitLab documents 0 as "no milestone".
      if (update.milestone === null) body['milestone_id'] = 0;
      if (update.assignee !== undefined) {
        // GitLab Free has a single assignee: always send zero or one.
        body['assignee_ids'] = update.assignee === null ? [] : [await userId(update.assignee)];
      }
      const milestone = update.milestone;
      if (milestone !== undefined && milestone !== null) {
        const { id } = await projectMilestone(path, milestone);
        const updated = await putIssue(path, number, { ...body, milestone_id: id });
        // GitLab silently drops an unknown `milestone_id` (deleted since the lookup).
        const got = updated.milestone?.title ?? null;
        if (got !== milestone) {
          throw new ForgeError(
            `GitLab at ${host} did not set the milestone "${milestone}" in ${path} (it answered ${got === null ? 'no milestone' : `"${got}"`}).`,
            http.context(200),
          );
        }
        return snapshot(updated);
      }
      if (Object.keys(body).length === 0) {
        return snapshot(await http.json('GET', issuePath(path, number), issueSchema));
      }
      return snapshot(await putIssue(path, number, body));
    },

    async addLabels(path, number, labels) {
      if (labels.length === 0) return;
      await putIssue(path, number, { add_labels: labels.join(',') });
    },

    async removeLabels(path, number, labels) {
      if (labels.length === 0) return;
      await putIssue(path, number, { remove_labels: labels.join(',') });
    },

    async listLabels(path) {
      const labels = await http.all(`${project(path)}/labels`, labelSchema);
      return labels.map((label): ForgeLabel => ({
        name: label.name,
        color: label.color.toLowerCase(),
        description: label.description ?? '',
      }));
    },

    async createLabel(path, label) {
      const created = await http.json('POST', `${project(path)}/labels`, labelSchema, {
        body: { name: label.name, color: label.color, description: label.description },
      });
      return {
        name: created.name,
        color: created.color.toLowerCase(),
        description: created.description ?? '',
      };
    },

    async listComments(path, number) {
      const notes = await issueNotes(path, number);
      return notes.filter((note) => !note.system).map((note) => commentOf(number, note));
    },

    async createComment(path, number, body) {
      const note = await http.json('POST', `${issuePath(path, number)}/notes`, noteSchema, {
        body: { body },
      });
      return commentOf(number, note);
    },

    async updateComment(path, commentId, body) {
      const parsed = parseCommentId(commentId);
      if (!parsed)
        throw notFound(`Comment ${commentId} not found in ${path} on GitLab at ${host}.`);
      const note = await http.json(
        'PUT',
        `${issuePath(path, parsed.number)}/notes/${String(parsed.noteId)}`,
        noteSchema,
        { body: { body } },
      );
      return commentOf(parsed.number, note);
    },

    async listAssignableUsers(path) {
      const users = await http.all(`${project(path)}/users`, userSchema);
      return users.map(userOf).sort((a, b) => a.login.localeCompare(b.login));
    },

    listLabelEvents: labelEvents,

    async listStateEvents(path, number) {
      const events = await http.all(
        `${issuePath(path, number)}/resource_state_events`,
        stateEventSchema,
      );
      return events
        .flatMap((event): ForgeStateEvent[] =>
          // `opened` is the creation, `locked` no state change: only closing and reopening count.
          event.state === 'closed' || event.state === 'reopened'
            ? [
                {
                  action: event.state,
                  actor: event.user?.username ?? '',
                  createdAt: event.created_at,
                },
              ]
            : [],
        )
        .sort(byTime);
    },

    async listMilestones(path) {
      const milestones = await http.all(`${project(path)}/milestones`, milestoneSchema);
      return milestones.map(milestoneOf);
    },

    async createMilestone(path, milestone) {
      const body: Record<string, unknown> = {
        title: milestone.title,
        description: milestone.description,
      };
      if (milestone.startDate !== undefined) body['start_date'] = milestone.startDate;
      let created: GitLabMilestone;
      try {
        created = await http.json('POST', `${project(path)}/milestones`, milestoneSchema, {
          body,
        });
      } catch (error) {
        // GitLab refuses a project milestone whose title a parent group's milestone already has
        // (HTTP 400): say so, as for the other writes to a group milestone. When the lookup
        // fails too, GitLab's own error is the one to report.
        if (error instanceof ForgeError && error.status === 400) {
          const inGroup = await groupMilestoneHolds(path, milestone.title).catch(() => false);
          if (inGroup) {
            throw notFound(
              `Milestone "${milestone.title}" cannot be created in ${path} on GitLab at ${host}: a parent group has a milestone with that title, and KanbAI only uses project milestones. Rename the group milestone to free the title.`,
            );
          }
        }
        throw error;
      }
      return milestoneOf(created);
    },

    async updateMilestone(path, title, update) {
      const body: Record<string, unknown> = {};
      if (update.description !== undefined) body['description'] = update.description;
      if (update.dueDate !== undefined) body['due_date'] = update.dueDate;
      if (update.state !== undefined) {
        body['state_event'] = update.state === 'closed' ? 'close' : 'activate';
      }
      const milestone = await projectMilestone(path, title);
      const updated = await http.json(
        'PUT',
        `${project(path)}/milestones/${String(milestone.id)}`,
        milestoneSchema,
        { body },
      );
      return milestoneOf(updated);
    },

    async getLinkedChangeRequests(path, number) {
      // `closed_by` lists the merge requests that close the issue when merged: `Closes #n` in one
      // that targets the default branch. `related_merge_requests` lists every merge request that
      // mentions the issue (`Refs #n`, a branch named after it), closing ones included.
      const [closing, related] = await Promise.all([
        http.all(`${issuePath(path, number)}/closed_by`, mergeRequestSchema),
        http.all(`${issuePath(path, number)}/related_merge_requests`, mergeRequestSchema),
      ]);
      const read = (request: GitLabMergeRequest): LinkedChangeRequestRead => ({
        url: request.web_url,
        // `group/project!12`: the project path, then the merge request's number.
        path: request.references.full.slice(0, request.references.full.lastIndexOf('!')),
        number: request.iid,
        title: request.title,
        merged: request.state === 'merged',
        abandoned: request.state === 'closed',
      });
      const closingReads = closing.map(read);
      const listed = new Set(closingReads.map((request) => request.url));
      // `closed_by` only lists the merge requests of the issue's own project. One from another
      // project that says `Closes group/project#n` closes the issue too, but comes back only as
      // related: ask it which issues it closes. Usually none, so usually no extra request.
      const issue = `${path}#${String(number)}`.toLowerCase();
      const crossProject = related
        .map(read)
        .filter(
          (request) =>
            !request.abandoned &&
            !listed.has(request.url) &&
            request.path.toLowerCase() !== path.toLowerCase(),
        );
      const closesIssue = await Promise.all(
        crossProject.map((request) =>
          perRequestLimit(async () => {
            const issues = await http.all(
              `${project(request.path)}/merge_requests/${String(request.number)}/closes_issues`,
              closingIssueSchema,
            );
            return issues.some((closed) => closed.references?.full.toLowerCase() === issue);
          }),
        ),
      );
      const crossClosing = crossProject.filter((_, index) => closesIssue[index] === true);
      return mergeLinkedChangeRequests([...closingReads, ...crossClosing], related.map(read));
    },

    async listOpenChangeRequests(path) {
      const requests = await http.all(`${project(path)}/merge_requests`, openMergeRequestSchema, {
        state: 'opened',
        order_by: 'created_at',
        sort: 'asc',
      });
      // The list does not say who approved: one more request per merge request.
      return Promise.all(
        requests.map((request) =>
          perRequestLimit(async (): Promise<ForgeOpenChangeRequest> => {
            const approvals = await http.json(
              'GET',
              `${project(path)}/merge_requests/${String(request.iid)}/approvals`,
              mergeRequestApprovalsSchema,
            );
            const approvedBy = approvals.approved_by.map((approval) => approval.user.username);
            return {
              number: request.iid,
              title: request.title,
              url: request.web_url,
              author: request.author.username,
              draft: request.draft,
              createdAt: request.created_at,
              updatedAt: request.updated_at,
              approvedBy: approvedBy.sort(),
              approved: mergeable(
                approvals.approvals_required ?? 0,
                approvals.approved,
                approvedBy,
              ),
            };
          }),
        ),
      );
    },

    async uploadFile(path, file) {
      const form = new FormData();
      const type = file.contentType === undefined ? {} : { type: file.contentType };
      // A copy: the Blob takes an `ArrayBuffer`-backed view, not any `Uint8Array`.
      form.append('file', new Blob([new Uint8Array(file.content)], type), file.name);
      const upload = await http.form(`${project(path)}/uploads`, form, uploadSchema);
      const segment = upload.url.slice(upload.url.lastIndexOf('/') + 1);
      let name: string;
      try {
        name = decodeURIComponent(segment);
      } catch {
        name = segment;
      }
      // `/-/project/<id>`, followed by `/uploads/<secret>/<file>`: neither has a `/`.
      const base = upload.full_path.slice(0, upload.full_path.lastIndexOf('/uploads/'));
      return {
        name,
        url: `https://${host}${upload.full_path}`,
        uploadsUrl: `https://${host}${base}`,
        markdown: upload.markdown,
      };
    },

    async readTaskBundle(path, number, options = {}): Promise<TaskDetailBundle> {
      const includeRules = options.rulesFile !== undefined;
      const includeLabels = options.includeLabels === true;
      const gqlPromise = http.graphql(
        GL_TASK_DETAIL_BUNDLE_QUERY,
        {
          fullPath: path,
          iid: String(number),
          rulesPaths: [options.rulesFile ?? '.kanbai.yaml'],
          includeRules,
          includeLabels,
        },
        glGqlTaskBundleSchema,
      );
      // GitLab resource label/state events and MR links are REST-only; run them in parallel with
      // the GraphQL query so everything finishes in 1 single network wave.
      const restOthers = Promise.all([
        client.listLabelEvents(path, number),
        client.listStateEvents(path, number),
        client.getLinkedChangeRequests(path, number),
      ]);
      restOthers.catch(() => undefined);

      const { project: proj } = await gqlPromise;
      if (proj === null) {
        throw notFound(`Not found on GitLab at ${host}: ${project(path)}.`);
      }
      const repository = glGqlRepoOf(proj);
      const rawBlob = proj.repository?.blobs?.nodes[0]?.rawBlob;
      const file =
        !proj.repository?.rootRef || rawBlob === undefined || rawBlob === null ? null : rawBlob;
      const labels =
        proj.labels === undefined
          ? undefined
          : proj.labels.pageInfo.hasNextPage
            ? await client.listLabels(proj.fullPath)
            : proj.labels.nodes.map((l) => ({
                name: l.title,
                color: l.color.toLowerCase(),
                description: l.description ?? '',
              }));
      const milestones = proj.milestones.pageInfo.hasNextPage
        ? await client.listMilestones(proj.fullPath)
        : proj.milestones.nodes.map(glGqlMilestoneOf);

      if (proj.issue === null) {
        return {
          repository,
          ...(includeRules ? { file } : {}),
          ...(labels === undefined ? {} : { labels }),
          issue: null,
          comments: [],
          labelEvents: [],
          stateEvents: [],
          milestones,
          linkedChangeRequests: [],
        };
      }

      const projectNumber = parseGidNumber(proj.id);
      const issue = glGqlIssueOf(projectNumber, proj.issue);
      const commentsPromise = proj.issue.notes.pageInfo.hasNextPage
        ? client.listComments(path, number)
        : Promise.resolve(glGqlNotesOf(number, proj.issue.notes.nodes));
      const [comments, [labelEvents, stateEvents, linkedChangeRequests]] = await Promise.all([
        commentsPromise,
        restOthers,
      ]);

      return {
        repository,
        ...(includeRules ? { file } : {}),
        ...(labels === undefined ? {} : { labels }),
        issue,
        comments,
        labelEvents,
        stateEvents,
        milestones,
        linkedChangeRequests,
      };
    },

    async readRepoBacklog(path, options): Promise<RepoBacklogBundle> {
      const { project: proj } = await http.graphql(
        GL_REPO_BACKLOG_QUERY,
        {
          fullPath: path,
          rulesPaths: [options.rulesFile],
          includeLabels: options.includeLabels,
          includeMilestones: options.includeMilestones,
        },
        glGqlBacklogBundleSchema,
      );
      if (proj === null) {
        throw notFound(`Not found on GitLab at ${host}: ${project(path)}.`);
      }
      return hydrateBacklogProject(proj);
    },

    async readRepoSprintBoard(path, options): Promise<RepoSprintBoardBundle> {
      const { project: proj } = await http.graphql(
        GL_REPO_SPRINT_BOARD_QUERY,
        {
          fullPath: path,
          rulesPaths: [options.rulesFile],
          includeLabels: options.includeLabels,
        },
        glGqlSprintBoardBundleSchema,
      );
      if (proj === null) {
        throw notFound(`Not found on GitLab at ${host}: ${project(path)}.`);
      }
      return hydrateSprintBoardProject(proj);
    },

    async readMultiRepoBacklog(paths, options) {
      return runMultiProjectQuery(
        paths,
        'GitLabMultiRepoBacklog',
        '$rulesPaths: [String!]!, $includeLabels: Boolean!, $includeMilestones: Boolean!',
        {
          rulesPaths: [options.rulesFile],
          includeLabels: options.includeLabels,
          includeMilestones: options.includeMilestones,
        },
        GL_BACKLOG_FIELDS,
        glGqlBacklogProjectSchema,
        (_path, proj) => hydrateBacklogProject(proj),
      );
    },

    async readMultiRepoSprintBoard(paths, options) {
      return runMultiProjectQuery(
        paths,
        'GitLabMultiRepoSprintBoard',
        '$rulesPaths: [String!]!, $includeLabels: Boolean!',
        {
          rulesPaths: [options.rulesFile],
          includeLabels: options.includeLabels,
        },
        GL_SPRINT_BOARD_FIELDS,
        glGqlSprintBoardProjectSchema,
        (_path, proj) => hydrateSprintBoardProject(proj),
      );
    },

    async listMultiRepoMilestones(paths) {
      return runMultiProjectQuery(
        paths,
        'GitLabMultiRepoMilestones',
        '',
        {},
        GL_MILESTONES_ONLY_FIELDS,
        glGqlMilestonesOnlyProjectSchema,
        async (path, proj) =>
          proj.milestones.pageInfo.hasNextPage
            ? client.listMilestones(path)
            : proj.milestones.nodes.map(glGqlMilestoneOf),
      );
    },

    async readMultiRepoRules(paths, rulesFile) {
      return runMultiProjectQuery(
        paths,
        'GitLabMultiRepoRules',
        '$rulesPaths: [String!]!',
        { rulesPaths: [rulesFile] },
        GL_RULES_FIELDS,
        glGqlRulesOnlyProjectSchema,
        (_path, proj) => {
          const rawBlob = proj.repository?.blobs?.nodes[0]?.rawBlob;
          const file =
            !proj.repository?.rootRef || rawBlob === undefined || rawBlob === null ? null : rawBlob;
          return Promise.resolve<RepoRulesRead>({
            repository: glGqlRepoOf(proj),
            file,
          });
        },
      );
    },
  };

  async function runMultiProjectQuery<TRaw, TOut>(
    paths: readonly string[],
    operationName: string,
    extraVarDecls: string,
    extraVars: Record<string, unknown>,
    fields: string,
    projectSchemaGql: z.ZodType<TRaw>,
    hydrate: (path: string, raw: TRaw) => Promise<TOut>,
  ): Promise<ReadonlyMap<string, RepoBatchItem<TOut>>> {
    const results = new Map<string, RepoBatchItem<TOut>>();
    await Promise.all(
      glChunk(paths, GL_MULTI_REPO_BATCH_SIZE).map(async (batch) => {
        const varDecls: string[] = [];
        const vars: Record<string, unknown> = { ...extraVars };
        const selections: string[] = [];
        const shape: Record<string, z.ZodType<TRaw | null>> = {};
        batch.forEach((path, index) => {
          const alias = `r${String(index)}`;
          const pVar = `p${String(index)}`;
          varDecls.push(`$${pVar}: ID!`);
          vars[pVar] = path;
          selections.push(`${alias}: project(fullPath: $${pVar}) { ${fields} }`);
          shape[alias] = projectSchemaGql.nullable();
        });
        if (extraVarDecls !== '') varDecls.push(extraVarDecls);
        const query = `query ${operationName}(${varDecls.join(', ')}) { ${selections.join('\n')} }`;
        const data = await http.graphql(query, vars, z.object(shape));
        await Promise.all(
          batch.map(async (path, index) => {
            const raw = data[`r${String(index)}`];
            if (raw === null || raw === undefined) {
              results.set(path, {
                ok: false,
                error: notFound(`Not found on GitLab at ${host}: ${project(path)}.`),
              });
              return;
            }
            try {
              results.set(path, { ok: true, value: await hydrate(path, raw) });
            } catch (error) {
              results.set(path, { ok: false, error });
            }
          }),
        );
      }),
    );
    return results;
  }

  async function hydrateBacklogProject(
    proj: z.output<typeof glGqlBacklogProjectSchema>,
  ): Promise<RepoBacklogBundle> {
    const repository = glGqlRepoOf(proj);
    const rawBlob = proj.repository?.blobs?.nodes[0]?.rawBlob;
    const file =
      !proj.repository?.rootRef || rawBlob === undefined || rawBlob === null ? null : rawBlob;
    const labels =
      proj.labels === undefined
        ? undefined
        : proj.labels.pageInfo.hasNextPage
          ? await client.listLabels(proj.fullPath)
          : proj.labels.nodes.map((l) => ({
              name: l.title,
              color: l.color.toLowerCase(),
              description: l.description ?? '',
            }));
    const milestones =
      proj.milestones === undefined
        ? undefined
        : proj.milestones.pageInfo.hasNextPage
          ? await client.listMilestones(proj.fullPath)
          : proj.milestones.nodes.map(glGqlMilestoneOf);
    const projectNumber = parseGidNumber(proj.id);
    const openIssues = proj.openIssues.pageInfo.hasNextPage
      ? await client.listOpenIssues(proj.fullPath)
      : proj.openIssues.nodes.map((i) => glGqlIssueOf(projectNumber, i));
    return {
      repository,
      file,
      ...(labels === undefined ? {} : { labels }),
      ...(milestones === undefined ? {} : { milestones }),
      openIssues,
    };
  }

  async function hydrateSprintBoardProject(
    proj: z.output<typeof glGqlSprintBoardProjectSchema>,
  ): Promise<RepoSprintBoardBundle> {
    const repository = glGqlRepoOf(proj);
    const rawBlob = proj.repository?.blobs?.nodes[0]?.rawBlob;
    const file =
      !proj.repository?.rootRef || rawBlob === undefined || rawBlob === null ? null : rawBlob;
    const labels =
      proj.labels === undefined
        ? undefined
        : proj.labels.pageInfo.hasNextPage
          ? await client.listLabels(proj.fullPath)
          : proj.labels.nodes.map((l) => ({
              name: l.title,
              color: l.color.toLowerCase(),
              description: l.description ?? '',
            }));
    const milestones = proj.milestones.pageInfo.hasNextPage
      ? await client.listMilestones(proj.fullPath)
      : proj.milestones.nodes.map(glGqlMilestoneOf);

    const openTitles = new Set(milestones.filter((m) => m.state === 'open').map((m) => m.title));
    const milestoneIssues: Record<string, IssueWithComments[]> = {};
    if (!proj.sprintIssues.pageInfo.hasNextPage) {
      for (const title of openTitles) milestoneIssues[title] = [];
      const projectNumber = parseGidNumber(proj.id);
      for (const rawIssue of proj.sprintIssues.nodes) {
        const ms = rawIssue.milestone;
        if (!ms || ms.groupMilestone === true || !openTitles.has(ms.title)) continue;
        const issue = glGqlIssueOf(projectNumber, rawIssue);
        const comments = rawIssue.notes.pageInfo.hasNextPage
          ? await client.listComments(proj.fullPath, issue.number)
          : glGqlNotesOf(issue.number, rawIssue.notes.nodes);
        milestoneIssues[ms.title]?.push({ issue, comments });
      }
    }
    return {
      repository,
      file,
      ...(labels === undefined ? {} : { labels }),
      milestones,
      milestoneIssues,
    };
  }

  return client;
}

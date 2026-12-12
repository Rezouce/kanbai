import {
  activeSprintNumber,
  createLimiter,
  ForgeError,
  ForgeNotFoundError,
  ForgeUnknownAssigneeError,
  mergeLinkedChangeRequests,
  sprintMilestoneTitle,
  type ForgeClient,
  type ForgeComment,
  type ForgeLabel,
  type ForgeLabelEvent,
  type ForgeMilestone,
  type ForgeOpenChangeRequest,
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
import { batchAlias, runAliasedBatch } from '../graphql-batch.js';
import { compactQuery, gitlabComplexity } from '../graphql-cost.js';
import { GitLabHttp, type FetchLike } from './http.js';
import {
  closingIssueSchema,
  glGqlBacklogProjectSchema,
  glGqlOpenIssuesPageSchema,
  glGqlMilestonesProjectSchema,
  glGqlRulesProjectSchema,
  glGqlSprintBoardProjectSchema,
  glGqlSprintIssuesProjectSchema,
  glGqlTaskProjectSchema,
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
  type GitLabGqlProject,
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

/**
 * Page sizes of the bundle reads (task screens). GitLab refuses an authenticated query that scores
 * over 250 (`gitlabComplexity`): each field scores, and a connection of 100 items doubles the score
 * of what it selects. A list longer than its page is read again on its own: the backlog's open
 * issues by cursor, the rest over REST.
 */
export const GITLAB_BUNDLE_PAGES = {
  /** Labels and milestones of a project, its open issues, the issues of one sprint milestone. */
  list: 100,
  issueLabels: 20,
  /** GitLab Free assigns one user to an issue. */
  issueAssignees: 5,
  /** Comments of the task of the task screen. */
  taskNotes: 100,
  /** Comments of each issue of the sprint board. */
  sprintNotes: 30,
} as const;

/**
 * Most projects in one batched query, and the highest score KanbAI gives one query: GitLab's limit
 * of 250, with a margin for what the score does not foresee.
 */
export const GITLAB_BATCH_PROJECTS = 5;
export const GITLAB_COMPLEXITY_BUDGET = 200;

const G = GITLAB_BUNDLE_PAGES;

const GL_ISSUE_FRAGMENT = `fragment KanbaiIssue on Issue {
  iid title description state createdAt updatedAt webUrl
  author { username }
  milestone { title groupMilestone }
  labels(first: ${String(G.issueLabels)}) { pageInfo { hasNextPage } nodes { title } }
  assignees(first: ${String(G.issueAssignees)}) {
    pageInfo { hasNextPage }
    nodes { username name avatarUrl }
  }
}`;

const GL_NOTE_FRAGMENT = `fragment KanbaiNote on Note {
  id system author { username } body createdAt updatedAt
}`;

const GL_MILESTONE_FRAGMENT = `fragment KanbaiMilestone on Milestone {
  title state description startDate dueDate
}`;

const GL_PROJECT_FRAGMENT = `fragment KanbaiProject on Project {
  id fullPath webUrl
  repository { rootRef blobs(paths: $rulesPaths) { nodes { rawBlob } } }
}`;

/** The labels of the project and of its ancestor groups, as REST lists them. */
const GL_LABELS_SELECTION = `labels(first: ${String(G.list)}, includeAncestorGroups: true) @include(if: $includeLabels) {
  pageInfo { hasNextPage }
  nodes { title color description }
}`;

/** Milestones of the project itself: parent groups' milestones are not sprints. */
const GL_MILESTONES_SELECTION = `milestones(first: ${String(G.list)}, includeAncestors: false) {
  pageInfo { hasNextPage }
  nodes { ...KanbaiMilestone }
}`;

export const GITLAB_TASK_BUNDLE_QUERY = `query KanbaiTask(
  $fullPath: ID!
  $iid: String!
  $rulesPaths: [String!]!
  $includeLabels: Boolean!
) {
  project(fullPath: $fullPath) {
    ...KanbaiProject
    ${GL_LABELS_SELECTION}
    ${GL_MILESTONES_SELECTION}
    issue(iid: $iid) {
      ...KanbaiIssue
      notes(first: ${String(G.taskNotes)}) { pageInfo { hasNextPage } nodes { ...KanbaiNote } }
    }
  }
}
${GL_PROJECT_FRAGMENT}
${GL_MILESTONE_FRAGMENT}
${GL_ISSUE_FRAGMENT}
${GL_NOTE_FRAGMENT}`;

/** What a batched query reads of each unit (`a<i>: project(fullPath: $p<i>)`), and its fragments. */
interface GitLabBatchShape {
  readonly operation: string;
  /** Variables of each unit besides `$p<i>`, `<i>` standing for its index. */
  readonly unitVariables: string;
  /** Variables shared by every unit, declared once. */
  readonly sharedVariables: string;
  readonly fields: string;
  readonly fragments: readonly string[];
}

const GL_BACKLOG_SHAPE: GitLabBatchShape = {
  operation: 'KanbaiBacklog',
  unitVariables: '',
  sharedVariables:
    '$rulesPaths: [String!]!, $includeLabels: Boolean!, $includeMilestones: Boolean!',
  fields: `...KanbaiProject
    ${GL_LABELS_SELECTION}
    milestones(first: ${String(G.list)}, includeAncestors: false) @include(if: $includeMilestones) {
      pageInfo { hasNextPage }
      nodes { ...KanbaiMilestone }
    }
    openIssues: issues(state: opened, first: ${String(G.list)}) {
      pageInfo { hasNextPage endCursor }
      nodes { ...KanbaiIssue }
    }`,
  fragments: [GL_PROJECT_FRAGMENT, GL_MILESTONE_FRAGMENT, GL_ISSUE_FRAGMENT],
};

/** The open issues after `$cursor`: the pages that follow those of the backlog bundle. */
export const GITLAB_OPEN_ISSUES_PAGE_QUERY = `query KanbaiOpenIssues($fullPath: ID!, $cursor: String!) {
  project(fullPath: $fullPath) {
    issues(state: opened, first: ${String(G.list)}, after: $cursor) {
      pageInfo { hasNextPage endCursor }
      nodes { ...KanbaiIssue }
    }
  }
}
${GL_ISSUE_FRAGMENT}`;

/** First step of the sprint board: the project, its labels and milestones. */
const GL_SPRINT_BOARD_SHAPE: GitLabBatchShape = {
  operation: 'KanbaiSprintBoard',
  unitVariables: '',
  sharedVariables: '$rulesPaths: [String!]!, $includeLabels: Boolean!',
  fields: `...KanbaiProject
    ${GL_LABELS_SELECTION}
    ${GL_MILESTONES_SELECTION}`,
  fragments: [GL_PROJECT_FRAGMENT, GL_MILESTONE_FRAGMENT],
};

/** Second step of the sprint board: the issues and comments of one milestone. */
const GL_SPRINT_ISSUES_SHAPE: GitLabBatchShape = {
  operation: 'KanbaiSprintIssues',
  unitVariables: '$t<i>: String!',
  sharedVariables: '',
  fields: `id
    issues(milestoneTitle: [$t<i>], first: ${String(G.list)}) {
      pageInfo { hasNextPage }
      nodes {
        ...KanbaiIssue
        notes(first: ${String(G.sprintNotes)}) { pageInfo { hasNextPage } nodes { ...KanbaiNote } }
      }
    }`,
  fragments: [GL_ISSUE_FRAGMENT, GL_NOTE_FRAGMENT],
};

const GL_MILESTONES_SHAPE: GitLabBatchShape = {
  operation: 'KanbaiMilestones',
  unitVariables: '',
  sharedVariables: '',
  fields: GL_MILESTONES_SELECTION,
  fragments: [GL_MILESTONE_FRAGMENT],
};

const GL_RULES_SHAPE: GitLabBatchShape = {
  operation: 'KanbaiRules',
  unitVariables: '',
  sharedVariables: '$rulesPaths: [String!]!',
  fields: '...KanbaiProject',
  fragments: [GL_PROJECT_FRAGMENT],
};

export const GITLAB_BATCH_SHAPES = {
  backlog: GL_BACKLOG_SHAPE,
  sprintBoard: GL_SPRINT_BOARD_SHAPE,
  sprintIssues: GL_SPRINT_ISSUES_SHAPE,
  milestones: GL_MILESTONES_SHAPE,
  rules: GL_RULES_SHAPE,
} as const;

/** The batched query of `shape` for `count` units, the i-th under `batchAlias(i)`. */
export function gitlabBatchQuery(shape: GitLabBatchShape, count: number): string {
  const variables: string[] = [];
  const selections: string[] = [];
  for (let index = 0; index < count; index += 1) {
    const i = String(index);
    variables.push(`$p${i}: ID!`);
    if (shape.unitVariables !== '') variables.push(shape.unitVariables.replaceAll('<i>', i));
    selections.push(
      `${batchAlias(index)}: project(fullPath: $p${i}) {\n    ${shape.fields.replaceAll('<i>', i)}\n  }`,
    );
  }
  if (shape.sharedVariables !== '') variables.push(shape.sharedVariables);
  return `query ${shape.operation}(${variables.join(', ')}) {\n  ${selections.join('\n  ')}\n}\n${shape.fragments.join('\n')}`;
}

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

  /**
   * An avatar URL as REST gives it. GraphQL gives the avatar a user uploaded as a path of the
   * GitLab host (`/uploads/-/system/user/avatar/…`), which a browser would ask KanbAI for.
   */
  const absoluteAvatarUrl = (url: string): string =>
    url.startsWith('/') && !url.startsWith('//') ? `https://${host}${url}` : url;

  /** An issue of a bundle, as `snapshot` gives it from REST. */
  function gqlSnapshot(projectNumber: number, issue: GitLabGqlIssue): IssueSnapshot {
    return {
      number: Number(issue.iid),
      title: issue.title,
      body: issue.description ?? '',
      state: issue.state === 'opened' ? 'open' : 'closed',
      labels: issue.labels.nodes.map((label) => label.title),
      assignees: issue.assignees.nodes.map((user) => ({
        login: user.username,
        name: user.name ?? null,
        avatarUrl: absoluteAvatarUrl(user.avatarUrl ?? ''),
      })),
      authorLogin: issue.author.username,
      createdAt: issue.createdAt,
      updatedAt: issue.updatedAt,
      // As over REST, the milestone of a parent group keeps its title: the issue is in it.
      milestone: issue.milestone?.title ?? null,
      webUrl: issue.webUrl,
      uploadsUrl: uploadsUrl(projectNumber),
    };
  }

  /** Whether the bundle has every label and assignee of an issue. */
  const gqlIssueComplete = (issue: GitLabGqlIssue): boolean =>
    !issue.labels.pageInfo.hasNextPage && !issue.assignees.pageInfo.hasNextPage;

  function gqlComments(number: number, notes: readonly GitLabGqlNote[]): ForgeComment[] {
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

  function gqlMilestoneOf(milestone: GitLabGqlMilestone): ForgeMilestone {
    return {
      title: milestone.title,
      state: milestone.state === 'active' ? 'open' : 'closed',
      description: milestone.description ?? '',
      ...(milestone.startDate ? { startDate: milestone.startDate } : {}),
      ...(milestone.dueDate ? { dueDate: milestone.dueDate } : {}),
    };
  }

  /** The repository and rules file of a bundle, as `getRepository` and `readFile` give them. */
  function gqlRules(project: GitLabGqlProject): RepoRulesRead {
    const rootRef = project.repository?.rootRef;
    const blob = project.repository?.blobs?.nodes[0]?.rawBlob;
    return {
      repository: {
        path: project.fullPath,
        defaultBranch: rootRef ?? '',
        webUrl: project.webUrl,
      },
      // An empty repository has no default branch, hence no file.
      file: rootRef ? (blob ?? null) : null,
    };
  }

  /** The labels of a bundle, over REST when they did not fit; undefined when not asked. */
  async function gqlLabels(project: GitLabGqlProject): Promise<ForgeLabel[] | undefined> {
    if (project.labels === undefined) return undefined;
    if (project.labels.pageInfo.hasNextPage) return client.listLabels(project.fullPath);
    return project.labels.nodes.map((label) => ({
      name: label.title,
      color: label.color.toLowerCase(),
      description: label.description ?? '',
    }));
  }

  /** The milestones of a bundle, over REST when they did not fit. */
  async function gqlMilestones(
    path: string,
    milestones: GitLabGqlProject['milestones'],
  ): Promise<ForgeMilestone[]> {
    if (milestones === undefined || milestones.pageInfo.hasNextPage)
      return client.listMilestones(path);
    return milestones.nodes.map(gqlMilestoneOf);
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

    async readTaskBundle(path, number, options): Promise<TaskDetailBundle> {
      const answer = http.graphqlAnswer(compactQuery(GITLAB_TASK_BUNDLE_QUERY), {
        fullPath: path,
        iid: String(number),
        rulesPaths: [options.rulesFile],
        includeLabels: options.includeLabels,
      });
      // Resource events and merge request links are REST only: read at the same time.
      const events = Promise.all([
        client.listLabelEvents(path, number),
        client.listStateEvents(path, number),
        client.getLinkedChangeRequests(path, number),
      ]);
      // Unused when the issue is missing (a merge request number): their 404 is then nobody's.
      events.catch(() => undefined);
      const { data, errors } = await answer;
      if (errors.length > 0) throw http.refused(errors);
      const what = `issue ${String(number)} of ${path}`;
      const { project: found } = http.parseGraphql(
        data,
        z.object({ project: glGqlTaskProjectSchema.nullable() }),
        what,
      );
      // GraphQL does not follow the redirect of a renamed project: the caller reads it over REST.
      if (found === null) throw notFound(`Not found on GitLab at ${host}: ${project(path)}.`);
      const [labels, milestones] = await Promise.all([
        gqlLabels(found),
        gqlMilestones(path, found.milestones),
      ]);
      const base = { ...gqlRules(found), ...(labels === undefined ? {} : { labels }), milestones };
      const rawIssue = found.issue;
      if (rawIssue === null) {
        return {
          ...base,
          issue: null,
          comments: [],
          labelEvents: [],
          stateEvents: [],
          linkedChangeRequests: [],
        };
      }
      const [issue, comments, [labelEvents, stateEvents, linkedChangeRequests]] = await Promise.all(
        [
          gqlIssueComplete(rawIssue)
            ? gqlSnapshot(parseGidNumber(found.id), rawIssue)
            : client.getIssue(path, number),
          rawIssue.notes.pageInfo.hasNextPage
            ? client.listComments(path, number)
            : gqlComments(number, rawIssue.notes.nodes),
          events,
        ],
      );
      return { ...base, issue, comments, labelEvents, stateEvents, linkedChangeRequests };
    },

    readMultiRepoBacklog(paths, options) {
      return runProjectBatch(
        GITLAB_BATCH_SHAPES.backlog,
        paths.map((path) => ({ key: path, path, variables: {} })),
        {
          rulesPaths: [options.rulesFile],
          includeLabels: options.includeLabels,
          includeMilestones: options.includeMilestones,
        },
        glGqlBacklogProjectSchema,
        async (path, found): Promise<RepoBacklogBundle> => {
          const [labels, milestones, openIssues] = await Promise.all([
            gqlLabels(found),
            found.milestones === undefined ? undefined : gqlMilestones(path, found.milestones),
            backlogIssues(path, parseGidNumber(found.id), found.openIssues),
          ]);
          return {
            ...gqlRules(found),
            ...(labels === undefined ? {} : { labels }),
            ...(milestones === undefined ? {} : { milestones }),
            openIssues,
          };
        },
      );
    },

    async readMultiRepoSprintBoard(paths, options) {
      // GitLab milestones have no issue list: first the milestones, then the issues of the active
      // sprint of the user's team only, so that past sprints and other teams' are never read.
      type Project = Omit<RepoSprintBoardBundle, 'milestoneIssues'>;
      type IssuesRead = RepoBatchItem<readonly IssueWithComments[] | null> | undefined;
      const known = new Map<string, Project>();
      const reads = new Map<string, { title: string; read: Promise<IssuesRead> }>();
      // The active sprint over the projects read so far: the highest with an open milestone.
      const activeTitle = (): string | null => {
        const active = activeSprintNumber(
          [...known.values()].flatMap((bundle) => bundle.milestones),
          options.team,
        );
        return active === null ? null : sprintMilestoneTitle(active, options.team);
      };
      const readIssues = (candidates: readonly string[], title: string | null): void => {
        const withSprint = candidates.filter((path) =>
          known.get(path)?.milestones.some((milestone) => milestone.title === title),
        );
        if (title === null || withSprint.length === 0) return;
        const batch = milestoneIssues(withSprint, title);
        for (const path of withSprint) {
          reads.set(path, { title, read: batch.then((items) => items.get(path)) });
        }
      };
      // The issues of the projects of a query are asked as soon as it answers, without waiting for
      // the queries of the other projects.
      let answered: string[] = [];
      let pending: ReturnType<typeof setImmediate> | undefined;
      const flush = (): void => {
        pending = undefined;
        readIssues(answered, activeTitle());
        answered = [];
      };
      const projects = await runProjectBatch(
        GITLAB_BATCH_SHAPES.sprintBoard,
        paths.map((path) => ({ key: path, path, variables: {} })),
        { rulesPaths: [options.rulesFile], includeLabels: options.includeLabels },
        glGqlSprintBoardProjectSchema,
        async (path, found): Promise<Project> => {
          const [labels, milestones] = await Promise.all([
            gqlLabels(found),
            gqlMilestones(path, found.milestones),
          ]);
          return { ...gqlRules(found), ...(labels === undefined ? {} : { labels }), milestones };
        },
        (path, item) => {
          if (!item.ok) return;
          known.set(path, item.value);
          answered.push(path);
          pending ??= setImmediate(flush);
        },
      );
      if (pending !== undefined) {
        clearImmediate(pending);
        flush();
      }
      // Over every project the active sprint may be another: the issues asked for another title
      // are asked again for this one.
      const title = activeTitle();
      readIssues(
        [...known.keys()].filter((path) => reads.get(path)?.title !== title),
        title,
      );
      const results = new Map<string, RepoBatchItem<RepoSprintBoardBundle>>();
      await Promise.all(
        paths.map(async (path) => {
          const bundle = known.get(path);
          if (bundle === undefined) {
            const failed = projects.get(path);
            results.set(path, {
              ok: false,
              error:
                failed?.ok === false
                  ? failed.error
                  : notFound(`Not found on GitLab at ${host}: ${project(path)}.`),
            });
            return;
          }
          // A milestone whose issues failed or did not all fit is left out: read over REST.
          const read = reads.get(path);
          const page = read?.title === title ? await read?.read : undefined;
          const entries = page?.ok === true ? page.value : null;
          results.set(path, {
            ok: true,
            value: {
              ...bundle,
              milestoneIssues: title === null || entries === null ? {} : { [title]: entries },
            },
          });
        }),
      );
      return results;
    },

    readMultiRepoMilestoneIssues(paths, title) {
      return milestoneIssues(paths, title);
    },

    listMultiRepoMilestones(paths) {
      return runProjectBatch(
        GITLAB_BATCH_SHAPES.milestones,
        paths.map((path) => ({ key: path, path, variables: {} })),
        {},
        glGqlMilestonesProjectSchema,
        (path, found) => gqlMilestones(path, found.milestones),
      );
    },

    readMultiRepoRules(paths, rulesFile) {
      return runProjectBatch(
        GITLAB_BATCH_SHAPES.rules,
        paths.map((path) => ({ key: path, path, variables: {} })),
        { rulesPaths: [rulesFile] },
        glGqlRulesProjectSchema,
        (_path, found) => Promise.resolve(gqlRules(found)),
      );
    },
  };

  /**
   * The issues of the milestone `title` in each project, with their comments: null for a project
   * where they go on past the page or one of them has more labels or assignees than the query
   * reads (read over REST by the caller).
   */
  function milestoneIssues(
    paths: readonly string[],
    title: string,
  ): Promise<Map<string, RepoBatchItem<readonly IssueWithComments[] | null>>> {
    return runProjectBatch(
      GITLAB_BATCH_SHAPES.sprintIssues,
      paths.map((path) => ({ key: path, path, variables: { t: title } })),
      {},
      glGqlSprintIssuesProjectSchema,
      (_path, found) => {
        if (found.issues.pageInfo.hasNextPage) return Promise.resolve(null);
        // GitLab filters by title: a parent group's milestone of that title is not this one.
        const own = found.issues.nodes.filter((issue) => issue.milestone?.groupMilestone !== true);
        if (!own.every(gqlIssueComplete)) return Promise.resolve(null);
        const projectNumber = parseGidNumber(found.id);
        return Promise.resolve(
          own.map((issue) => {
            const snapshot = gqlSnapshot(projectNumber, issue);
            return {
              issue: snapshot,
              // Comments that did not fit are read by the caller, with its limit on reads.
              comments: issue.notes.pageInfo.hasNextPage
                ? null
                : gqlComments(snapshot.number, issue.notes.nodes),
            };
          }),
        );
      },
    );
  }

  /**
   * The open issues of a backlog bundle: those it read, then the next pages by cursor. When one of
   * them has more labels or assignees than the bundle reads, or a page gives no cursor to go on
   * with, the list is read over REST.
   */
  async function backlogIssues(
    path: string,
    projectNumber: number,
    first: z.output<typeof glGqlBacklogProjectSchema>['openIssues'],
  ): Promise<IssueSnapshot[]> {
    const issues = [...first.nodes];
    let { pageInfo } = first;
    while (pageInfo.hasNextPage) {
      const cursor = pageInfo.endCursor;
      if (cursor === null || cursor === undefined) return client.listOpenIssues(path);
      const { data, errors } = await http.graphqlAnswer(
        compactQuery(GITLAB_OPEN_ISSUES_PAGE_QUERY),
        { fullPath: path, cursor },
      );
      if (errors.length > 0) throw http.refused(errors);
      const next = http.parseGraphql(data, glGqlOpenIssuesPageSchema, path).project;
      if (next === null) throw notFound(`Not found on GitLab at ${host}: ${project(path)}.`);
      issues.push(...next.issues.nodes);
      pageInfo = next.issues.pageInfo;
    }
    if (!issues.every(gqlIssueComplete)) return client.listOpenIssues(path);
    return issues.map((issue) => gqlSnapshot(projectNumber, issue));
  }

  /**
   * Reads `shape` for every unit with `runAliasedBatch`: at most `GITLAB_BATCH_PROJECTS` units and
   * `GITLAB_COMPLEXITY_BUDGET` per query. A unit fails alone when GitLab answers an error at its
   * alias, when its project is null (missing, or renamed: GraphQL does not follow the redirect) or
   * invalid, or when a list that did not fit fails over REST.
   */
  function runProjectBatch<TRaw, TOut>(
    shape: (typeof GITLAB_BATCH_SHAPES)[keyof typeof GITLAB_BATCH_SHAPES],
    units: readonly {
      readonly key: string;
      readonly path: string;
      readonly variables: Readonly<Record<string, unknown>>;
    }[],
    sharedVariables: Record<string, unknown>,
    schema: z.ZodType<TRaw>,
    hydrate: (path: string, raw: TRaw) => Promise<TOut>,
    settled?: (path: string, item: RepoBatchItem<TOut>) => void,
  ): Promise<Map<string, RepoBatchItem<TOut>>> {
    const unitCost = gitlabComplexity(gitlabBatchQuery(shape, 1), sharedVariables);
    return runAliasedBatch({
      units,
      keyOf: (unit) => unit.key,
      maxUnits: GITLAB_BATCH_PROJECTS,
      costOf: () => unitCost,
      budget: GITLAB_COMPLEXITY_BUDGET,
      send: (chunk) => {
        const variables: Record<string, unknown> = { ...sharedVariables };
        chunk.forEach((unit, index) => {
          variables[`p${String(index)}`] = unit.path;
          for (const [name, value] of Object.entries(unit.variables)) {
            variables[`${name}${String(index)}`] = value;
          }
        });
        return http.graphqlAnswer(compactQuery(gitlabBatchQuery(shape, chunk.length)), variables);
      },
      read: async (unit, raw, errors) => {
        if (errors.length > 0) throw http.refused(errors);
        if (raw === null) throw notFound(`Not found on GitLab at ${host}: ${project(unit.path)}.`);
        return hydrate(unit.path, http.parseGraphql(raw, schema, unit.path));
      },
      refused: (errors) => http.refused(errors),
      settled: (unit, item) => settled?.(unit.path, item),
    });
  }

  return client;
}

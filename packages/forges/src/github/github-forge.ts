import type {
  ForgeChangeRequest,
  ForgeClient,
  ForgeComment,
  ForgeLabel,
  ForgeLabelEvent,
  ForgeMilestone,
  ForgeOpenChangeRequest,
  ForgeRepository,
  ForgeStateEvent,
  IssueSnapshot,
  IssueWithComments,
  LinkedChangeRequestRead,
  RepoBacklogBundle,
  RepoBatchItem,
  RepoRulesRead,
  RepoSprintBoardBundle,
  TaskDetailBundle,
} from '@kanbai/core';
import {
  ForgeError,
  ForgeNotFoundError,
  ForgeUnknownAssigneeError,
  mergeLinkedChangeRequests,
} from '@kanbai/core';
import { z } from 'zod';
import { normalizeHost, resolveHost } from '../auth/host.js';
import type { RetryOptions } from '../retry.js';
import { GitHubHttp, isInvalidField, type FetchLike } from './http.js';
import {
  closingPullRequestsSchema,
  commentIssueSchema,
  commentSchema,
  contentSchema,
  gqlBacklogBundleSchema,
  gqlBacklogRepoSchema,
  gqlMilestonesOnlyRepoSchema,
  gqlSprintBoardBundleSchema,
  gqlSprintBoardRepoSchema,
  gqlTaskDetailBundleSchema,
  issueSchema,
  labelSchema,
  linkedPullRequestSchema,
  loginOf,
  milestoneSchema,
  openPullRequestsSchema,
  referencingPullRequestsSchema,
  repositorySchema,
  stateEventsSchema,
  timelineSchema,
  userSchema,
  type GitHubGqlComment,
  type GitHubGqlIssue,
  type GitHubGqlMilestone,
  type GitHubIssue,
  type GitHubMilestone,
  type TimelineNode,
} from './schemas.js';

export interface GitHubForgeOptions {
  /** `github.com`, or the host of a GitHub Enterprise Server. */
  readonly host: string;
  /**
   * The token, or a function that returns it (such as a `TokenProvider` bound to the host).
   * Read before every request, so a token provider can refresh it.
   */
  readonly token: string | (() => Promise<string>);
  /** Defaults to the global `fetch`. */
  readonly fetch?: FetchLike;
  /** Retries of transient errors (rate limits, 502, 503). Defaults to 3 attempts. */
  readonly retry?: RetryOptions;
}

const PAGE = 'per_page=100';

/**
 * How long a milestone list stays fresh enough to resolve a title without reading the milestone
 * again: a screen lists the milestones, then reads the issues of one of them.
 */
const MILESTONES_FRESH_MS = 5_000;

/** Time of day sent with a milestone due date: GitHub stores a date, shifted to US Pacific. */
const DUE_ON_TIME = 'T12:00:00Z';

const TIMELINE_QUERY = `query IssueTimeline($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    issue(number: $number) {
      timelineItems(first: 100, after: $cursor, itemTypes: [LABELED_EVENT, UNLABELED_EVENT]) {
        pageInfo { hasNextPage endCursor }
        nodes {
          __typename
          ... on LabeledEvent { createdAt actor { login } label { name } }
          ... on UnlabeledEvent { createdAt actor { login } label { name } }
        }
      }
    }
  }
}`;

const STATE_EVENTS_QUERY = `query IssueStateEvents($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    issue(number: $number) {
      timelineItems(first: 100, after: $cursor, itemTypes: [CLOSED_EVENT, REOPENED_EVENT]) {
        pageInfo { hasNextPage endCursor }
        nodes {
          __typename
          ... on ClosedEvent { createdAt actor { login } }
          ... on ReopenedEvent { createdAt actor { login } }
        }
      }
    }
  }
}`;

const CLOSING_QUERY = `query ClosingPullRequests($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    issue(number: $number) {
      closedByPullRequestsReferences(first: 100, after: $cursor, includeClosedPrs: true) {
        pageInfo { hasNextPage endCursor }
        nodes { url number title merged state repository { nameWithOwner } }
      }
    }
  }
}`;

/*
 * Every pull request or issue whose description or comment mentions the issue (`Refs #n`), in
 * this repository or another one. `closedByPullRequestsReferences` says which ones close it.
 */
const REFERENCING_QUERY = `query ReferencingPullRequests($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    issue(number: $number) {
      timelineItems(itemTypes: [CROSS_REFERENCED_EVENT], first: 100, after: $cursor) {
        pageInfo { hasNextPage endCursor }
        nodes {
          ... on CrossReferencedEvent {
            source { __typename ... on PullRequest { url number title merged state repository { nameWithOwner } } }
          }
        }
      }
    }
  }
}`;

/*
 * `latestOpinionatedReviews` holds the latest approval or change request of each reviewer;
 * a dismissed review is left out. 100 reviewers per pull request are read, more are ignored.
 */
const OPEN_PULL_REQUESTS_QUERY = `query OpenPullRequests($owner: String!, $name: String!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    pullRequests(states: OPEN, first: 50, after: $cursor, orderBy: { field: CREATED_AT, direction: ASC }) {
      pageInfo { hasNextPage endCursor }
      nodes {
        number
        title
        url
        isDraft
        createdAt
        updatedAt
        author { login }
        reviewDecision
        latestOpinionatedReviews(first: 100) { nodes { state author { login } } }
      }
    }
  }
}`;

const GQL_ISSUE_FIELDS = `
  number
  title
  body
  state
  createdAt
  updatedAt
  url
  author { login }
  milestone { title }
  labels(first: 100) { pageInfo { hasNextPage endCursor } nodes { name } }
  assignees(first: 20) { pageInfo { hasNextPage endCursor } nodes { login name avatarUrl } }
`;

const GQL_COMMENT_FIELDS = `
  databaseId
  author { login }
  body
  createdAt
  updatedAt
`;

const GQL_MILESTONE_FIELDS = `
  number
  title
  state
  description
  dueOn
`;

const TASK_DETAIL_BUNDLE_QUERY = `query TaskDetailBundle(
  $owner: String!
  $name: String!
  $number: Int!
  $rulesExpr: String!
  $includeRules: Boolean!
  $includeLabels: Boolean!
) {
  repository(owner: $owner, name: $name) {
    nameWithOwner
    url
    defaultBranchRef { name }
    rulesFile: object(expression: $rulesExpr) @include(if: $includeRules) { ... on Blob { text } }
    labels(first: 100) @include(if: $includeLabels) {
      pageInfo { hasNextPage endCursor }
      nodes { name color description }
    }
    milestones(first: 100) {
      pageInfo { hasNextPage endCursor }
      nodes { ${GQL_MILESTONE_FIELDS} }
    }
    issue(number: $number) {
      ${GQL_ISSUE_FIELDS}
      comments(first: 100) {
        pageInfo { hasNextPage endCursor }
        nodes { ${GQL_COMMENT_FIELDS} }
      }
      timelineItems(
        first: 100
        itemTypes: [LABELED_EVENT, UNLABELED_EVENT, CLOSED_EVENT, REOPENED_EVENT, CROSS_REFERENCED_EVENT]
      ) {
        pageInfo { hasNextPage endCursor }
        nodes {
          __typename
          ... on LabeledEvent { createdAt actor { login } label { name } }
          ... on UnlabeledEvent { createdAt actor { login } label { name } }
          ... on ClosedEvent { createdAt actor { login } }
          ... on ReopenedEvent { createdAt actor { login } }
          ... on CrossReferencedEvent {
            source { __typename ... on PullRequest { url number title merged state repository { nameWithOwner } } }
          }
        }
      }
      closedByPullRequestsReferences(first: 100, includeClosedPrs: true) {
        pageInfo { hasNextPage endCursor }
        nodes { url number title merged state repository { nameWithOwner } }
      }
    }
  }
}`;

const REPO_BACKLOG_FIELDS = `
  nameWithOwner
  url
  defaultBranchRef { name }
  rulesFile: object(expression: $rulesExpr) { ... on Blob { text } }
  labels(first: 100) @include(if: $includeLabels) {
    pageInfo { hasNextPage endCursor }
    nodes { name color description }
  }
  milestones(first: 100) @include(if: $includeMilestones) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GQL_MILESTONE_FIELDS} }
  }
  openIssues: issues(states: [OPEN], first: 100, orderBy: { field: CREATED_AT, direction: DESC }) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GQL_ISSUE_FIELDS} }
  }
`;

const REPO_BACKLOG_QUERY = `query RepoBacklog(
  $owner: String!
  $name: String!
  $rulesExpr: String!
  $includeLabels: Boolean!
  $includeMilestones: Boolean!
) {
  repository(owner: $owner, name: $name) {
    ${REPO_BACKLOG_FIELDS}
  }
}`;

const REPO_SPRINT_BOARD_FIELDS = `
  nameWithOwner
  url
  defaultBranchRef { name }
  rulesFile: object(expression: $rulesExpr) { ... on Blob { text } }
  labels(first: 100) @include(if: $includeLabels) {
    pageInfo { hasNextPage endCursor }
    nodes { name color description }
  }
  allMilestones: milestones(first: 100, orderBy: { field: NUMBER, direction: DESC }) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GQL_MILESTONE_FIELDS} }
  }
  openMilestones: milestones(states: [OPEN], first: 20, orderBy: { field: NUMBER, direction: DESC }) {
    pageInfo { hasNextPage endCursor }
    nodes {
      ${GQL_MILESTONE_FIELDS}
      issues(first: 100) {
        pageInfo { hasNextPage endCursor }
        nodes {
          ${GQL_ISSUE_FIELDS}
          comments(first: 100) {
            pageInfo { hasNextPage endCursor }
            nodes { ${GQL_COMMENT_FIELDS} }
          }
        }
      }
    }
  }
`;

/** Max repositories combined into one GraphQL batch query (stays well under node/complexity limits). */
const MULTI_REPO_BATCH_SIZE = 5;

const REPO_RULES_FIELDS = `
  nameWithOwner
  url
  defaultBranchRef { name }
  rulesFile: object(expression: $rulesExpr) { ... on Blob { text } }
`;

const REPO_MILESTONES_FIELDS = `
  milestones(first: 100) {
    pageInfo { hasNextPage endCursor }
    nodes { ${GQL_MILESTONE_FIELDS} }
  }
`;

const gqlRulesOnlyRepoSchema = z.object({
  nameWithOwner: z.string(),
  url: z.string(),
  defaultBranchRef: z.object({ name: z.string() }).nullable(),
  rulesFile: z.object({ text: z.string().nullable().optional() }).nullable().optional(),
});

function chunk<T>(items: readonly T[], size: number): T[][] {
  const out: T[][] = [];
  for (let i = 0; i < items.length; i += size) out.push(items.slice(i, i + size));
  return out;
}

const REPO_SPRINT_BOARD_QUERY = `query RepoSprintBoard(
  $owner: String!
  $name: String!
  $rulesExpr: String!
  $includeLabels: Boolean!
) {
  repository(owner: $owner, name: $name) {
    ${REPO_SPRINT_BOARD_FIELDS}
  }
}`;

/** A pull request of either list, as `mergeLinkedChangeRequests` reads it. */
function linkedRead(
  pullRequest: z.output<typeof linkedPullRequestSchema>,
): LinkedChangeRequestRead {
  const { url, number, title, merged, state, repository } = pullRequest;
  return {
    url,
    path: repository.nameWithOwner,
    number,
    title,
    merged,
    abandoned: state === 'CLOSED' && !merged,
  };
}

/** `#rrggbb`, lower-cased, from GitHub's `rrggbb`. */
const colorOf = (color: string): string => `#${color.replace(/^#/, '').toLowerCase()}`;

const byCreation = <T extends { readonly createdAt: string }>(a: T, b: T): number =>
  Date.parse(a.createdAt) - Date.parse(b.createdAt);

/** `YYYY-MM-DD` of a GitHub `due_on`, which is a date stored as a timestamp. */
const dateOf = (dueOn: string): string => dueOn.slice(0, 10);

/**
 * `ForgeClient` for github.com and GitHub Enterprise Server, on the REST API (v3) and GraphQL for
 * timelines, closing pull requests and open pull requests. Uses `fetch` directly: the adapter needs a dozen endpoints,
 * which Octokit would bring with several dependencies and its own error and pagination types.
 */
export function createGitHubForge(options: GitHubForgeOptions): ForgeClient {
  const host = normalizeHost(options.host);
  const endpoints = resolveHost('github', host);
  const { token } = options;
  const http = new GitHubHttp({
    host,
    restBaseUrl: endpoints.restBaseUrl,
    // resolveHost always gives GitHub a GraphQL endpoint.
    graphqlUrl: endpoints.graphqlUrl ?? `${endpoints.restBaseUrl}/graphql`,
    token: typeof token === 'string' ? () => Promise.resolve(token) : token,
    fetch: options.fetch ?? ((input, init) => fetch(input, init)),
    ...(options.retry === undefined ? {} : { retry: options.retry }),
  });

  /** Milestones by title, per repository, loaded on first use. */
  const milestoneCache = new Map<string, Map<string, GitHubMilestone>>();
  /** When the milestones of each repository were last listed (`Date.now()`). */
  const milestonesListedAt = new Map<string, number>();
  /**
   * Issue numbers already verified not to be pull requests (`owner/name#n`, lower-cased).
   * An issue never turns into a pull request on GitHub, so `listComments`, `addLabels` and
   * `createComment` can skip the redundant `GET /issues/:n` check for issues already read.
   */
  const knownIssues = new Set<string>();
  const issueKey = (path: string, number: number): string =>
    `${path.toLowerCase()}#${String(number)}`;
  const markKnownIssue = (path: string, number: number): void => {
    knownIssues.add(issueKey(path, number));
  };

  /**
   * Maps GitHub's 422 on `assignees` (a login it cannot assign to the repository's issues) to
   * `ForgeUnknownAssigneeError`; any other error is thrown again.
   */
  const unknownAssignee =
    (path: string, login: string | null | undefined) =>
    (error: unknown): never => {
      if (typeof login === 'string' && isInvalidField(error, 'assignees')) {
        throw new ForgeUnknownAssigneeError(
          login,
          `${login} cannot be assigned to the issues of ${path} on ${host}.`,
          { forge: 'github', host, status: 422, cause: error },
        );
      }
      throw error;
    };

  function split(path: string): { owner: string; name: string; prefix: string } {
    const parts = path.split('/');
    const [owner, name] = parts;
    if (parts.length !== 2 || !owner || !name) {
      throw http.notFound(`Repository ${path} not found on ${host}: expected owner/name.`);
    }
    return {
      owner,
      name,
      prefix: `/repos/${encodeURIComponent(owner)}/${encodeURIComponent(name)}`,
    };
  }

  const repoWhat = (path: string): string => `Repository ${path}`;
  const issueWhat = (path: string, number: number): string => `Issue ${path}#${String(number)}`;

  function snapshot(issue: GitHubIssue): IssueSnapshot {
    return {
      number: issue.number,
      title: issue.title,
      body: issue.body ?? '',
      state: issue.state,
      labels: issue.labels.map((label) => (typeof label === 'string' ? label : label.name)),
      assignees: (issue.assignees ?? []).map((user) => ({
        login: user.login,
        name: user.name ?? null,
        avatarUrl: user.avatar_url,
      })),
      authorLogin: loginOf(issue.user),
      createdAt: issue.created_at,
      updatedAt: issue.updated_at,
      milestone: issue.milestone?.title ?? null,
      webUrl: issue.html_url,
      uploadsUrl: null,
    };
  }

  function milestoneOf(milestone: GitHubMilestone): ForgeMilestone {
    return {
      title: milestone.title,
      state: milestone.state,
      description: milestone.description ?? '',
      ...(milestone.due_on === null ? {} : { dueDate: dateOf(milestone.due_on) }),
    };
  }

  async function loadMilestones(path: string): Promise<GitHubMilestone[]> {
    const { prefix } = split(path);
    const milestones = await http.restAll(
      `${prefix}/milestones?state=all&${PAGE}`,
      `Milestones of ${path}`,
      milestoneSchema,
    );
    milestoneCache.set(path, new Map(milestones.map((m) => [m.title, m])));
    milestonesListedAt.set(path, Date.now());
    return milestones;
  }

  /**
   * The milestone titled `title`, null when the repository has none. A cached number can be stale
   * (the milestone was deleted, or renamed and replaced by a new one with that title): it is read
   * again first, and the whole list is reloaded on a miss or a mismatch. For a read
   * (`use: 'read'`), a list read less than `MILESTONES_FRESH_MS` ago is taken as it is, a title
   * missing from it included: reading again would hardly be fresher. A write (`use: 'write'`)
   * always reads the milestone again.
   */
  async function findMilestone(
    path: string,
    title: string,
    use: 'read' | 'write',
  ): Promise<GitHubMilestone | null> {
    const cached = milestoneCache.get(path)?.get(title);
    const listedAt = milestonesListedAt.get(path);
    if (use === 'read' && listedAt !== undefined && Date.now() - listedAt < MILESTONES_FRESH_MS) {
      return cached ?? null;
    }
    if (cached) {
      const { prefix } = split(path);
      try {
        const current = await http.restParsed(
          { path: `${prefix}/milestones/${String(cached.number)}` },
          `Milestone "${title}" of ${path}`,
          milestoneSchema,
        );
        if (current.title === title) {
          cacheMilestone(path, current);
          return current;
        }
      } catch (error) {
        if (!(error instanceof ForgeNotFoundError)) throw error;
      }
    }
    await loadMilestones(path);
    return milestoneCache.get(path)?.get(title) ?? null;
  }

  function cacheMilestone(path: string, milestone: GitHubMilestone): void {
    milestoneCache.get(path)?.set(milestone.title, milestone);
  }

  async function fetchIssue(path: string, number: number): Promise<GitHubIssue> {
    const { prefix } = split(path);
    const issue = await http.restParsed(
      { path: `${prefix}/issues/${String(number)}` },
      issueWhat(path, number),
      issueSchema,
    );
    if (issue.pull_request !== undefined) {
      throw http.notFound(`${issueWhat(path, number)} not found on ${host}: it is a pull request.`);
    }
    markKnownIssue(path, issue.number);
    return issue;
  }

  async function listIssues(path: string, query: string): Promise<IssueSnapshot[]> {
    const { prefix } = split(path);
    const issues = await http.restAll(
      `${prefix}/issues?${query}&${PAGE}`,
      `Issues of ${path}`,
      issueSchema,
    );
    const onlyIssues = issues.filter((issue) => issue.pull_request === undefined);
    for (const issue of onlyIssues) markKnownIssue(path, issue.number);
    return onlyIssues.map(snapshot);
  }

  async function timeline(path: string, number: number): Promise<TimelineNode[]> {
    const { owner, name } = split(path);
    const nodes: TimelineNode[] = [];
    let cursor: string | null = null;
    do {
      const data: z.output<typeof timelineSchema> = await http.graphql(
        TIMELINE_QUERY,
        { owner, name, number, cursor },
        issueWhat(path, number),
        timelineSchema,
      );
      const { issue } = data.repository;
      nodes.push(...issue.timelineItems.nodes);
      const { pageInfo } = issue.timelineItems;
      cursor = pageInfo.hasNextPage ? pageInfo.endCursor : null;
    } while (cursor !== null);
    return nodes;
  }

  function commentOf(comment: z.output<typeof commentSchema>): ForgeComment {
    return {
      id: String(comment.id),
      author: loginOf(comment.user),
      body: comment.body ?? '',
      createdAt: comment.created_at,
      updatedAt: comment.updated_at,
    };
  }

  const labelOf = (label: z.output<typeof labelSchema>): ForgeLabel => ({
    name: label.name,
    color: colorOf(label.color),
    description: label.description ?? '',
  });

  function gqlSnapshot(path: string, issue: GitHubGqlIssue): IssueSnapshot {
    markKnownIssue(path, issue.number);
    return {
      number: issue.number,
      title: issue.title,
      body: issue.body,
      state: issue.state === 'OPEN' ? 'open' : 'closed',
      labels: issue.labels.nodes.map((l) => l.name),
      assignees: issue.assignees.nodes.map((u) => ({
        login: u.login,
        name: u.name ?? null,
        avatarUrl: u.avatarUrl,
      })),
      authorLogin: loginOf(issue.author),
      createdAt: issue.createdAt,
      updatedAt: issue.updatedAt,
      milestone: issue.milestone?.title ?? null,
      webUrl: issue.url,
      uploadsUrl: null,
    };
  }

  function gqlCommentOf(comment: GitHubGqlComment): ForgeComment {
    return {
      id: String(comment.databaseId ?? ''),
      author: loginOf(comment.author),
      body: comment.body,
      createdAt: comment.createdAt,
      updatedAt: comment.updatedAt,
    };
  }

  function gqlMilestoneOf(milestone: GitHubGqlMilestone): GitHubMilestone {
    return {
      number: milestone.number,
      title: milestone.title,
      state: milestone.state === 'OPEN' ? 'open' : 'closed',
      description: milestone.description ?? null,
      due_on: milestone.dueOn ?? null,
    };
  }

  function recordMilestonesFromGql(
    path: string,
    raw: readonly GitHubGqlMilestone[],
  ): ForgeMilestone[] {
    const converted = raw.map(gqlMilestoneOf);
    milestoneCache.set(path, new Map(converted.map((m) => [m.title, m])));
    milestonesListedAt.set(path, Date.now());
    return converted.map(milestoneOf);
  }

  function gqlRepositoryOf(repo: {
    readonly nameWithOwner: string;
    readonly url: string;
    readonly defaultBranchRef: { readonly name: string } | null;
  }): ForgeRepository {
    return {
      path: repo.nameWithOwner,
      defaultBranch: repo.defaultBranchRef?.name ?? '',
      webUrl: repo.url,
    };
  }

  const client: ForgeClient = {
    forge: 'github',
    host,
    // Files dragged into an issue go through the web session, not the API.
    supportsUploads: false,

    async getCurrentUser() {
      const user = await http.restParsed({ path: '/user' }, 'The current user', userSchema);
      return { login: user.login, name: user.name ?? null, avatarUrl: user.avatar_url };
    },

    async getRepository(path) {
      const { prefix } = split(path);
      const repo = await http.restParsed({ path: prefix }, repoWhat(path), repositorySchema);
      return { path: repo.full_name, defaultBranch: repo.default_branch, webUrl: repo.html_url };
    },

    async readFile(path, filePath) {
      const { prefix } = split(path);
      const encoded = filePath.split('/').map(encodeURIComponent).join('/');
      const what = `File ${filePath} of ${path}`;
      let json: unknown;
      try {
        ({ json } = await http.rest({ path: `${prefix}/contents/${encoded}` }, what));
      } catch (error) {
        if (error instanceof ForgeNotFoundError) {
          // A 404 means a missing file or a missing repository: only the first one is null.
          await http.rest({ path: prefix }, repoWhat(path));
          return null;
        }
        throw error;
      }
      // A directory answers a list of its entries: there is no file at that path.
      if (Array.isArray(json)) return null;
      const content = http.parse(json, contentSchema, what);
      if (content.type !== 'file') return null;
      if (content.encoding !== 'base64' || content.content === undefined) {
        // GitHub sends no content above 1 MB; KanbAI only reads small files.
        throw new ForgeError(`${what} on ${host} is too large to read.`, {
          forge: 'github',
          host,
          status: null,
        });
      }
      return Buffer.from(content.content, 'base64').toString('utf8');
    },

    listOpenIssues(path) {
      return listIssues(path, 'state=open');
    },

    async getIssue(path, number) {
      return snapshot(await fetchIssue(path, number));
    },

    async listIssuesByMilestone(path, milestoneTitle) {
      const milestone = await findMilestone(path, milestoneTitle, 'read');
      if (milestone === null) return [];
      return listIssues(path, `milestone=${String(milestone.number)}&state=all`);
    },

    async createIssue(path, issue) {
      const { prefix } = split(path);
      const created = await http
        .restParsed(
          {
            method: 'POST',
            path: `${prefix}/issues`,
            body: {
              title: issue.title,
              body: issue.body,
              labels: issue.labels,
              assignees: issue.assignee === undefined ? [] : [issue.assignee],
            },
          },
          `Issues of ${path}`,
          issueSchema,
        )
        .catch(unknownAssignee(path, issue.assignee));
      markKnownIssue(path, created.number);
      return snapshot(created);
    },

    async updateIssue(path, number, update) {
      const { prefix } = split(path);
      // Checked first: the issues endpoints also write to pull requests.
      const current = await fetchIssue(path, number);
      const body: Record<string, unknown> = {};
      if (update.title !== undefined) body['title'] = update.title;
      if (update.body !== undefined) body['body'] = update.body;
      if (update.state !== undefined) {
        body['state'] = update.state;
        if (update.state === 'closed' && update.closeAsNotPlanned !== undefined) {
          body['state_reason'] = update.closeAsNotPlanned ? 'not_planned' : 'completed';
        }
      }
      if (update.assignee !== undefined) {
        body['assignees'] = update.assignee === null ? [] : [update.assignee];
      }
      if (update.milestone !== undefined) {
        if (update.milestone === null) {
          body['milestone'] = null;
        } else {
          const milestone = await findMilestone(path, update.milestone, 'write');
          if (milestone === null) {
            throw http.notFound(`Milestone "${update.milestone}" not found in ${path} on ${host}.`);
          }
          body['milestone'] = milestone.number;
        }
      }
      if (Object.keys(body).length === 0) return snapshot(current);
      const updated = await http
        .restParsed(
          { method: 'PATCH', path: `${prefix}/issues/${String(number)}`, body },
          issueWhat(path, number),
          issueSchema,
        )
        .catch(unknownAssignee(path, update.assignee));
      return snapshot(updated);
    },

    async addLabels(path, number, labels) {
      if (labels.length === 0) return;
      const { prefix } = split(path);
      if (!knownIssues.has(issueKey(path, number))) {
        await fetchIssue(path, number);
      }
      await http.rest(
        { method: 'POST', path: `${prefix}/issues/${String(number)}/labels`, body: { labels } },
        issueWhat(path, number),
      );
    },

    async removeLabels(path, number, labels) {
      if (labels.length === 0) return;
      const { prefix } = split(path);
      const issue = snapshot(await fetchIssue(path, number));
      // GitHub label names are case-insensitive; only the labels the issue has are removed.
      const wanted = new Set(labels.map((label) => label.toLowerCase()));
      for (const label of issue.labels.filter((name) => wanted.has(name.toLowerCase()))) {
        try {
          await http.rest(
            {
              method: 'DELETE',
              path: `${prefix}/issues/${String(number)}/labels/${encodeURIComponent(label)}`,
            },
            issueWhat(path, number),
          );
        } catch (error) {
          // Removed by someone else since the issue was read.
          if (error instanceof ForgeNotFoundError) continue;
          throw error;
        }
      }
    },

    async listLabels(path) {
      const { prefix } = split(path);
      const labels = await http.restAll(
        `${prefix}/labels?${PAGE}`,
        `Labels of ${path}`,
        labelSchema,
      );
      return labels.map(labelOf);
    },

    async createLabel(path, label) {
      const { prefix } = split(path);
      const created = await http.restParsed(
        {
          method: 'POST',
          path: `${prefix}/labels`,
          body: {
            name: label.name,
            color: label.color.replace(/^#/, ''),
            description: label.description,
          },
        },
        `Label "${label.name}" of ${path}`,
        labelSchema,
      );
      return labelOf(created);
    },

    async listComments(path, number) {
      const { prefix } = split(path);
      // The comments endpoint answers for a pull request too: fetchIssue refuses it, unless the
      // number was already read as an issue.
      const [, comments] = await Promise.all([
        knownIssues.has(issueKey(path, number)) ? undefined : fetchIssue(path, number),
        http.restAll(
          `${prefix}/issues/${String(number)}/comments?${PAGE}`,
          issueWhat(path, number),
          commentSchema,
        ),
      ]);
      return comments.map(commentOf).sort(byCreation);
    },

    async createComment(path, number, body) {
      const { prefix } = split(path);
      if (!knownIssues.has(issueKey(path, number))) {
        await fetchIssue(path, number);
      }
      const created = await http.restParsed(
        { method: 'POST', path: `${prefix}/issues/${String(number)}/comments`, body: { body } },
        issueWhat(path, number),
        commentSchema,
      );
      return commentOf(created);
    },

    async updateComment(path, commentId, body) {
      const { prefix } = split(path);
      const what = `Comment ${commentId} of ${path}`;
      if (!/^\d+$/.test(commentId)) throw http.notFound(`${what} not found on ${host}.`);
      // The endpoint edits pull request comments too: find the comment's issue and refuse a
      // pull request before writing.
      const comment = await http.restParsed(
        { path: `${prefix}/issues/comments/${commentId}` },
        what,
        commentIssueSchema,
      );
      const number = /\/issues\/(\d+)$/.exec(comment.issue_url)?.[1];
      if (number === undefined) throw http.notFound(`${what} not found on ${host}.`);
      await fetchIssue(path, Number(number));
      const updated = await http.restParsed(
        { method: 'PATCH', path: `${prefix}/issues/comments/${commentId}`, body: { body } },
        what,
        commentSchema,
      );
      return commentOf(updated);
    },

    async listAssignableUsers(path) {
      const { prefix } = split(path);
      const users = await http.restAll(
        `${prefix}/assignees?${PAGE}`,
        `Assignees of ${path}`,
        userSchema,
      );
      return users
        .map((user) => ({ login: user.login, name: user.name ?? null, avatarUrl: user.avatar_url }))
        .sort((a, b) => a.login.localeCompare(b.login));
    },

    async listLabelEvents(path, number): Promise<ForgeLabelEvent[]> {
      const nodes = await timeline(path, number);
      const events: ForgeLabelEvent[] = [];
      for (const node of nodes) {
        events.push({
          label: node.label.name,
          action: node.__typename === 'LabeledEvent' ? 'added' : 'removed',
          actor: loginOf(node.actor),
          createdAt: node.createdAt,
        });
      }
      // A stable sort keeps GitHub's order for events of the same second.
      return events.sort(byCreation);
    },

    async listStateEvents(path, number): Promise<ForgeStateEvent[]> {
      const { owner, name } = split(path);
      const events: ForgeStateEvent[] = [];
      let cursor: string | null = null;
      do {
        const data: z.output<typeof stateEventsSchema> = await http.graphql(
          STATE_EVENTS_QUERY,
          { owner, name, number, cursor },
          issueWhat(path, number),
          stateEventsSchema,
        );
        const items = data.repository.issue.timelineItems;
        for (const node of items.nodes) {
          events.push({
            action: node.__typename === 'ClosedEvent' ? 'closed' : 'reopened',
            actor: loginOf(node.actor),
            createdAt: node.createdAt,
          });
        }
        cursor = items.pageInfo.hasNextPage ? items.pageInfo.endCursor : null;
      } while (cursor !== null);
      // A stable sort keeps GitHub's order for events of the same second.
      return events.sort(byCreation);
    },

    async listMilestones(path) {
      return (await loadMilestones(path)).map(milestoneOf);
    },

    async createMilestone(path, milestone) {
      const { prefix } = split(path);
      // GitHub milestones have no start date: the description carries it.
      const created = await http.restParsed(
        {
          method: 'POST',
          path: `${prefix}/milestones`,
          body: { title: milestone.title, description: milestone.description },
        },
        `Milestone "${milestone.title}" of ${path}`,
        milestoneSchema,
      );
      cacheMilestone(path, created);
      return milestoneOf(created);
    },

    async updateMilestone(path, title, update) {
      const { prefix } = split(path);
      const what = `Milestone "${title}" of ${path}`;
      const milestone = await findMilestone(path, title, 'write');
      if (milestone === null) throw http.notFound(`${what} not found on ${host}.`);
      const body: Record<string, unknown> = {};
      if (update.description !== undefined) body['description'] = update.description;
      if (update.dueDate !== undefined) {
        body['due_on'] = update.dueDate === null ? null : `${update.dueDate}${DUE_ON_TIME}`;
      }
      if (update.state !== undefined) body['state'] = update.state;
      if (Object.keys(body).length === 0) return milestoneOf(milestone);
      const updated = await http.restParsed(
        { method: 'PATCH', path: `${prefix}/milestones/${String(milestone.number)}`, body },
        what,
        milestoneSchema,
      );
      cacheMilestone(path, updated);
      return milestoneOf(updated);
    },

    async getLinkedChangeRequests(path, number): Promise<ForgeChangeRequest[]> {
      const { owner, name } = split(path);
      const closing: LinkedChangeRequestRead[] = [];
      const referencing: LinkedChangeRequestRead[] = [];
      const readClosing = async (): Promise<void> => {
        let cursor: string | null = null;
        do {
          const data: z.output<typeof closingPullRequestsSchema> = await http.graphql(
            CLOSING_QUERY,
            { owner, name, number, cursor },
            issueWhat(path, number),
            closingPullRequestsSchema,
          );
          const references = data.repository.issue.closedByPullRequestsReferences;
          closing.push(...references.nodes.map(linkedRead));
          cursor = references.pageInfo.hasNextPage ? references.pageInfo.endCursor : null;
        } while (cursor !== null);
      };
      const readReferencing = async (): Promise<void> => {
        let cursor: string | null = null;
        do {
          const data: z.output<typeof referencingPullRequestsSchema> = await http.graphql(
            REFERENCING_QUERY,
            { owner, name, number, cursor },
            issueWhat(path, number),
            referencingPullRequestsSchema,
          );
          const items = data.repository.issue.timelineItems;
          for (const { source } of items.nodes) {
            if ('url' in source) referencing.push(linkedRead(source));
          }
          cursor = items.pageInfo.hasNextPage ? items.pageInfo.endCursor : null;
        } while (cursor !== null);
      };
      await Promise.all([readClosing(), readReferencing()]);
      return mergeLinkedChangeRequests(closing, referencing);
    },

    async listOpenChangeRequests(path): Promise<ForgeOpenChangeRequest[]> {
      const { owner, name } = split(path);
      const result: ForgeOpenChangeRequest[] = [];
      let cursor: string | null = null;
      do {
        const data: z.output<typeof openPullRequestsSchema> = await http.graphql(
          OPEN_PULL_REQUESTS_QUERY,
          { owner, name, cursor },
          repoWhat(path),
          openPullRequestsSchema,
        );
        const { pullRequests } = data.repository;
        for (const pullRequest of pullRequests.nodes) {
          result.push({
            number: pullRequest.number,
            title: pullRequest.title,
            url: pullRequest.url,
            author: loginOf(pullRequest.author),
            draft: pullRequest.isDraft,
            createdAt: pullRequest.createdAt,
            updatedAt: pullRequest.updatedAt,
            approvedBy: pullRequest.latestOpinionatedReviews.nodes
              .filter((review) => review.state === 'APPROVED')
              .map((review) => loginOf(review.author))
              .sort(),
            approved: pullRequest.reviewDecision === 'APPROVED',
          });
        }
        cursor = pullRequests.pageInfo.hasNextPage ? pullRequests.pageInfo.endCursor : null;
      } while (cursor !== null);
      return result;
    },

    uploadFile() {
      return Promise.reject(
        new ForgeError(
          `GitHub has no API to upload files: add them to the issue on ${host}, by dragging them into its description.`,
          { forge: 'github', host, status: null },
        ),
      );
    },

    async readTaskBundle(path, number, options = {}): Promise<TaskDetailBundle> {
      const { owner, name } = split(path);
      const includeRules = options.rulesFile !== undefined;
      const includeLabels = options.includeLabels === true;
      const { data } = await http.graphqlPartial(
        TASK_DETAIL_BUNDLE_QUERY,
        {
          owner,
          name,
          number,
          rulesExpr: `HEAD:${options.rulesFile ?? '.kanbai.yaml'}`,
          includeRules,
          includeLabels,
        },
        issueWhat(path, number),
        gqlTaskDetailBundleSchema,
      );
      const repo = data.repository;
      if (repo === null) {
        throw http.notFound(`${repoWhat(path)} not found on ${host}.`);
      }
      const repository = gqlRepositoryOf(repo);
      const file = repo.rulesFile?.text ?? null;
      const labels =
        repo.labels === undefined
          ? undefined
          : repo.labels.pageInfo.hasNextPage
            ? await client.listLabels(repo.nameWithOwner)
            : repo.labels.nodes.map(labelOf);
      const milestones = repo.milestones.pageInfo.hasNextPage
        ? await client.listMilestones(repo.nameWithOwner)
        : recordMilestonesFromGql(path, repo.milestones.nodes);

      if (repo.issue === null) {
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

      const rawIssue = repo.issue;
      const issue =
        rawIssue.labels.pageInfo.hasNextPage || rawIssue.assignees.pageInfo.hasNextPage
          ? await client.getIssue(path, number)
          : gqlSnapshot(path, rawIssue);
      const comments = rawIssue.comments.pageInfo.hasNextPage
        ? await client.listComments(path, number)
        : rawIssue.comments.nodes.map(gqlCommentOf).sort(byCreation);

      let labelEvents: ForgeLabelEvent[];
      let stateEvents: ForgeStateEvent[];
      let linkedChangeRequests: ForgeChangeRequest[];
      if (
        rawIssue.timelineItems.pageInfo.hasNextPage ||
        rawIssue.closedByPullRequestsReferences.pageInfo.hasNextPage
      ) {
        [labelEvents, stateEvents, linkedChangeRequests] = await Promise.all([
          client.listLabelEvents(path, number),
          client.listStateEvents(path, number),
          client.getLinkedChangeRequests(path, number),
        ]);
      } else {
        labelEvents = [];
        stateEvents = [];
        const referencing: LinkedChangeRequestRead[] = [];
        for (const node of rawIssue.timelineItems.nodes) {
          if (node.__typename === 'LabeledEvent' || node.__typename === 'UnlabeledEvent') {
            if ('label' in node) {
              labelEvents.push({
                label: node.label.name,
                action: node.__typename === 'LabeledEvent' ? 'added' : 'removed',
                actor: loginOf(node.actor),
                createdAt: node.createdAt,
              });
            }
          } else if (node.__typename === 'ClosedEvent' || node.__typename === 'ReopenedEvent') {
            if ('createdAt' in node) {
              stateEvents.push({
                action: node.__typename === 'ClosedEvent' ? 'closed' : 'reopened',
                actor: loginOf(node.actor),
                createdAt: node.createdAt,
              });
            }
          } else if (
            node.__typename === 'CrossReferencedEvent' &&
            'source' in node &&
            'url' in node.source
          ) {
            referencing.push(linkedRead(node.source));
          }
        }
        labelEvents.sort(byCreation);
        stateEvents.sort(byCreation);
        const closing = rawIssue.closedByPullRequestsReferences.nodes.map(linkedRead);
        linkedChangeRequests = mergeLinkedChangeRequests(closing, referencing);
      }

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
      const { owner, name } = split(path);
      const { data } = await http.graphqlPartial(
        REPO_BACKLOG_QUERY,
        {
          owner,
          name,
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
          includeMilestones: options.includeMilestones,
        },
        repoWhat(path),
        gqlBacklogBundleSchema,
      );
      if (data.repository === null) {
        throw http.notFound(`${repoWhat(path)} not found on ${host}.`);
      }
      return hydrateBacklogRepo(path, data.repository);
    },

    async readRepoSprintBoard(path, options): Promise<RepoSprintBoardBundle> {
      const { owner, name } = split(path);
      const { data } = await http.graphqlPartial(
        REPO_SPRINT_BOARD_QUERY,
        {
          owner,
          name,
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
        },
        repoWhat(path),
        gqlSprintBoardBundleSchema,
      );
      if (data.repository === null) {
        throw http.notFound(`${repoWhat(path)} not found on ${host}.`);
      }
      return hydrateSprintBoardRepo(path, data.repository);
    },

    async readMultiRepoBacklog(paths, options) {
      return runMultiRepoQuery(
        paths,
        'MultiRepoBacklog',
        '$rulesExpr: String!, $includeLabels: Boolean!, $includeMilestones: Boolean!',
        {
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
          includeMilestones: options.includeMilestones,
        },
        REPO_BACKLOG_FIELDS,
        gqlBacklogRepoSchema,
        (path, repo) => hydrateBacklogRepo(path, repo),
      );
    },

    async readMultiRepoSprintBoard(paths, options) {
      return runMultiRepoQuery(
        paths,
        'MultiRepoSprintBoard',
        '$rulesExpr: String!, $includeLabels: Boolean!',
        {
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
        },
        REPO_SPRINT_BOARD_FIELDS,
        gqlSprintBoardRepoSchema,
        (path, repo) => hydrateSprintBoardRepo(path, repo),
      );
    },

    async listMultiRepoMilestones(paths) {
      return runMultiRepoQuery(
        paths,
        'MultiRepoMilestones',
        '',
        {},
        REPO_MILESTONES_FIELDS,
        gqlMilestonesOnlyRepoSchema,
        async (path, repo) =>
          repo.milestones.pageInfo.hasNextPage
            ? client.listMilestones(path)
            : recordMilestonesFromGql(path, repo.milestones.nodes),
      );
    },

    async readMultiRepoRules(paths, rulesFile) {
      return runMultiRepoQuery(
        paths,
        'MultiRepoRules',
        '$rulesExpr: String!',
        { rulesExpr: `HEAD:${rulesFile}` },
        REPO_RULES_FIELDS,
        gqlRulesOnlyRepoSchema,
        (path, repo) =>
          Promise.resolve<RepoRulesRead>({
            repository: gqlRepositoryOf(repo),
            file: repo.rulesFile?.text ?? null,
          }),
      );
    },
  };

  async function runMultiRepoQuery<TRaw, TOut>(
    paths: readonly string[],
    operationName: string,
    extraVarDecls: string,
    extraVars: Record<string, unknown>,
    fields: string,
    repoSchema: z.ZodType<TRaw>,
    hydrate: (path: string, raw: TRaw) => Promise<TOut>,
  ): Promise<ReadonlyMap<string, RepoBatchItem<TOut>>> {
    const results = new Map<string, RepoBatchItem<TOut>>();
    const valid: { readonly path: string; readonly owner: string; readonly name: string }[] = [];
    for (const path of paths) {
      try {
        const { owner, name } = split(path);
        valid.push({ path, owner, name });
      } catch (error) {
        results.set(path, { ok: false, error });
      }
    }
    await Promise.all(
      chunk(valid, MULTI_REPO_BATCH_SIZE).map(async (batch) => {
        const varDecls: string[] = [];
        const vars: Record<string, unknown> = { ...extraVars };
        const selections: string[] = [];
        const shape: Record<string, z.ZodType<TRaw | null>> = {};
        batch.forEach((item, index) => {
          const alias = `r${String(index)}`;
          const oVar = `o${String(index)}`;
          const nVar = `n${String(index)}`;
          varDecls.push(`$${oVar}: String!, $${nVar}: String!`);
          vars[oVar] = item.owner;
          vars[nVar] = item.name;
          selections.push(`${alias}: repository(owner: $${oVar}, name: $${nVar}) { ${fields} }`);
          shape[alias] = repoSchema.nullable();
        });
        if (extraVarDecls !== '') varDecls.push(extraVarDecls);
        const query = `query ${operationName}(${varDecls.join(', ')}) { ${selections.join('\n')} }`;
        const { data } = await http.graphqlPartial(
          query,
          vars,
          `Batch ${operationName}`,
          z.object(shape),
        );
        await Promise.all(
          batch.map(async (item, index) => {
            const raw = data[`r${String(index)}`];
            if (raw === null || raw === undefined) {
              results.set(item.path, {
                ok: false,
                error: http.notFound(`${repoWhat(item.path)} not found on ${host}.`),
              });
              return;
            }
            try {
              results.set(item.path, { ok: true, value: await hydrate(item.path, raw) });
            } catch (error) {
              results.set(item.path, { ok: false, error });
            }
          }),
        );
      }),
    );
    return results;
  }

  async function hydrateBacklogRepo(
    path: string,
    repo: z.output<typeof gqlBacklogRepoSchema>,
  ): Promise<RepoBacklogBundle> {
    const repository = gqlRepositoryOf(repo);
    const file = repo.rulesFile?.text ?? null;
    const labels =
      repo.labels === undefined
        ? undefined
        : repo.labels.pageInfo.hasNextPage
          ? await client.listLabels(repo.nameWithOwner)
          : repo.labels.nodes.map(labelOf);
    const milestones =
      repo.milestones === undefined
        ? undefined
        : repo.milestones.pageInfo.hasNextPage
          ? await client.listMilestones(repo.nameWithOwner)
          : recordMilestonesFromGql(path, repo.milestones.nodes);
    const needsFullOpenIssues =
      repo.openIssues.pageInfo.hasNextPage ||
      repo.openIssues.nodes.some(
        (i) => i.labels.pageInfo.hasNextPage || i.assignees.pageInfo.hasNextPage,
      );
    const openIssues = needsFullOpenIssues
      ? await client.listOpenIssues(repo.nameWithOwner)
      : repo.openIssues.nodes.map((i) => gqlSnapshot(path, i));
    return {
      repository,
      file,
      ...(labels === undefined ? {} : { labels }),
      ...(milestones === undefined ? {} : { milestones }),
      openIssues,
    };
  }

  async function hydrateSprintBoardRepo(
    path: string,
    repo: z.output<typeof gqlSprintBoardRepoSchema>,
  ): Promise<RepoSprintBoardBundle> {
    const repository = gqlRepositoryOf(repo);
    const file = repo.rulesFile?.text ?? null;
    const labels =
      repo.labels === undefined
        ? undefined
        : repo.labels.pageInfo.hasNextPage
          ? await client.listLabels(repo.nameWithOwner)
          : repo.labels.nodes.map(labelOf);
    const milestones = repo.allMilestones.pageInfo.hasNextPage
      ? await client.listMilestones(repo.nameWithOwner)
      : recordMilestonesFromGql(path, repo.allMilestones.nodes);

    const milestoneIssues: Record<string, readonly IssueWithComments[]> = {};
    if (repo.openMilestones !== undefined && !repo.openMilestones.pageInfo.hasNextPage) {
      for (const ms of repo.openMilestones.nodes) {
        if (ms.issues.pageInfo.hasNextPage) continue;
        const entries: IssueWithComments[] = [];
        let complete = true;
        for (const rawIssue of ms.issues.nodes) {
          if (rawIssue.labels.pageInfo.hasNextPage || rawIssue.assignees.pageInfo.hasNextPage) {
            complete = false;
            break;
          }
          const issue = gqlSnapshot(path, rawIssue);
          const comments = rawIssue.comments.pageInfo.hasNextPage
            ? await client.listComments(path, issue.number)
            : rawIssue.comments.nodes.map(gqlCommentOf).sort(byCreation);
          entries.push({ issue, comments });
        }
        if (complete) {
          milestoneIssues[ms.title] = entries;
        }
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

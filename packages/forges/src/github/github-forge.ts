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
  parseSprintMilestoneTitle,
} from '@kanbai/core';
import { z } from 'zod';
import { normalizeHost, resolveHost } from '../auth/host.js';
import { batchAlias, runAliasedBatch, type GraphqlErrorEntry } from '../graphql-batch.js';
import { compactQuery, githubNodeCount } from '../graphql-cost.js';
import type { RetryOptions } from '../retry.js';
import { GitHubHttp, isInvalidField, type FetchLike } from './http.js';
import {
  closingPullRequestsSchema,
  commentIssueSchema,
  commentSchema,
  contentSchema,
  gqlBacklogRepoSchema,
  gqlMilestonesRepoSchema,
  gqlOpenIssuesPageSchema,
  gqlRulesRepoSchema,
  gqlSprintBoardRepoSchema,
  gqlTaskRepoSchema,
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
  type GitHubGqlTimelineNode,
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
          ... on LabeledEvent { createdAt actor { __typename login } label { name } }
          ... on UnlabeledEvent { createdAt actor { __typename login } label { name } }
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
          ... on ClosedEvent { createdAt actor { __typename login } }
          ... on ReopenedEvent { createdAt actor { __typename login } }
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
        author { __typename login }
        reviewDecision
        latestOpinionatedReviews(first: 100) { nodes { state author { __typename login } } }
      }
    }
  }
}`;

/**
 * Page sizes of the bundle reads (task screens). GitHub refuses a query over 500,000 nodes, counted
 * as the product of the `first` of nested connections (`githubNodeCount`): an issue list of 100
 * issues asks 100 times the labels, assignees and comments of one issue. A list longer than its
 * page is read again on its own (the backlog's open issues by cursor, the history through the
 * paginated timeline reads, the rest over REST), so these sizes only decide how often that happens.
 */
export const GITHUB_BUNDLE_PAGES = {
  /** Labels and milestones of a repository, its open issues, the issues of one sprint milestone. */
  list: 100,
  issueLabels: 30,
  /** GitHub assigns at most 10 users to an issue. */
  issueAssignees: 10,
  /** Comments, events and pull requests of the task of the task screen. */
  taskDetail: 100,
  /** Comments of each issue of the sprint board. */
  sprintComments: 40,
  /**
   * Open sprint milestones of the user's team whose issues the sprint board reads, latest created
   * first; others over REST. Sprints are created in order, so the first is the active sprint.
   */
  openMilestones: 2,
} as const;

/** Most repositories in one batched query, and the most nodes such a query may ask. */
export const GITHUB_BATCH_REPOS = 5;
export const GITHUB_BATCH_NODE_BUDGET = 250_000;

const P = GITHUB_BUNDLE_PAGES;

const ISSUE_FRAGMENT = `fragment KanbaiIssue on Issue {
  number title body state createdAt updatedAt url
  author { __typename login }
  milestone { title }
  labels(first: ${String(P.issueLabels)}) { pageInfo { hasNextPage } nodes { name } }
  assignees(first: ${String(P.issueAssignees)}) {
    pageInfo { hasNextPage }
    nodes { login name avatarUrl }
  }
}`;

const COMMENT_FRAGMENT = `fragment KanbaiComment on IssueComment {
  databaseId author { __typename login } body createdAt updatedAt
}`;

const MILESTONE_FRAGMENT = `fragment KanbaiMilestone on Milestone {
  number title state description dueOn
}`;

const REPO_FRAGMENT = `fragment KanbaiRepo on Repository {
  nameWithOwner url defaultBranchRef { name }
  rulesFile: object(expression: $rulesExpr) { ... on Blob { text } }
}`;

const LABELS_SELECTION = `labels(first: ${String(P.list)}) @include(if: $includeLabels) {
  pageInfo { hasNextPage }
  nodes { name color description }
}`;

export const GITHUB_TASK_BUNDLE_QUERY = `query KanbaiTask(
  $owner: String!
  $name: String!
  $number: Int!
  $rulesExpr: String!
  $includeLabels: Boolean!
) {
  repository(owner: $owner, name: $name) {
    ...KanbaiRepo
    ${LABELS_SELECTION}
    milestones(first: ${String(P.list)}) {
      pageInfo { hasNextPage }
      nodes { ...KanbaiMilestone }
    }
    issue(number: $number) {
      ...KanbaiIssue
      comments(first: ${String(P.taskDetail)}) {
        pageInfo { hasNextPage }
        nodes { ...KanbaiComment }
      }
      timelineItems(
        first: ${String(P.taskDetail)}
        itemTypes: [LABELED_EVENT, UNLABELED_EVENT, CLOSED_EVENT, REOPENED_EVENT, CROSS_REFERENCED_EVENT]
      ) {
        pageInfo { hasNextPage }
        nodes {
          __typename
          ... on LabeledEvent { createdAt actor { __typename login } label { name } }
          ... on UnlabeledEvent { createdAt actor { __typename login } label { name } }
          ... on ClosedEvent { createdAt actor { __typename login } }
          ... on ReopenedEvent { createdAt actor { __typename login } }
          ... on CrossReferencedEvent {
            source {
              __typename
              ... on PullRequest { url number title merged state repository { nameWithOwner } }
            }
          }
        }
      }
      closedByPullRequestsReferences(first: ${String(P.taskDetail)}, includeClosedPrs: true) {
        pageInfo { hasNextPage }
        nodes { url number title merged state repository { nameWithOwner } }
      }
    }
  }
}
${REPO_FRAGMENT}
${MILESTONE_FRAGMENT}
${ISSUE_FRAGMENT}
${COMMENT_FRAGMENT}`;

/** What a batched query reads of each repository, and the fragments it uses. */
interface BatchShape {
  readonly operation: string;
  /** Variables shared by every repository, declared once. */
  readonly sharedVariables: string;
  readonly fields: string;
  readonly fragments: readonly string[];
}

const BACKLOG_SHAPE: BatchShape = {
  operation: 'KanbaiBacklog',
  sharedVariables: '$rulesExpr: String!, $includeLabels: Boolean!, $includeMilestones: Boolean!',
  fields: `...KanbaiRepo
    ${LABELS_SELECTION}
    milestones(first: ${String(P.list)}) @include(if: $includeMilestones) {
      pageInfo { hasNextPage }
      nodes { ...KanbaiMilestone }
    }
    openIssues: issues(states: [OPEN], first: ${String(P.list)}) {
      pageInfo { hasNextPage endCursor }
      nodes { ...KanbaiIssue }
    }`,
  fragments: [REPO_FRAGMENT, MILESTONE_FRAGMENT, ISSUE_FRAGMENT],
};

/** The open issues after `$cursor`: the pages that follow those of the backlog bundle. */
export const GITHUB_OPEN_ISSUES_PAGE_QUERY = `query KanbaiOpenIssues($owner: String!, $name: String!, $cursor: String!) {
  repository(owner: $owner, name: $name) {
    issues(states: [OPEN], first: ${String(P.list)}, after: $cursor) {
      pageInfo { hasNextPage endCursor }
      nodes { ...KanbaiIssue }
    }
  }
}
${ISSUE_FRAGMENT}`;

const SPRINT_BOARD_SHAPE: BatchShape = {
  operation: 'KanbaiSprintBoard',
  sharedVariables: '$rulesExpr: String!, $includeLabels: Boolean!, $sprints: String!',
  fields: `...KanbaiRepo
    ${LABELS_SELECTION}
    milestones(first: ${String(P.list)}, orderBy: { field: NUMBER, direction: DESC }) {
      pageInfo { hasNextPage }
      nodes { ...KanbaiMilestone }
    }
    openMilestones: milestones(
      states: [OPEN]
      query: $sprints
      first: ${String(P.openMilestones)}
      orderBy: { field: NUMBER, direction: DESC }
    ) {
      nodes {
        title
        issues(first: ${String(P.list)}) {
          pageInfo { hasNextPage }
          nodes {
            ...KanbaiIssue
            comments(first: ${String(P.sprintComments)}) {
              pageInfo { hasNextPage }
              nodes { ...KanbaiComment }
            }
          }
        }
      }
    }`,
  fragments: [REPO_FRAGMENT, MILESTONE_FRAGMENT, ISSUE_FRAGMENT, COMMENT_FRAGMENT],
};

const MILESTONES_SHAPE: BatchShape = {
  operation: 'KanbaiMilestones',
  sharedVariables: '',
  fields: `milestones(first: ${String(P.list)}) {
      pageInfo { hasNextPage }
      nodes { ...KanbaiMilestone }
    }`,
  fragments: [MILESTONE_FRAGMENT],
};

const RULES_SHAPE: BatchShape = {
  operation: 'KanbaiRules',
  sharedVariables: '$rulesExpr: String!',
  fields: '...KanbaiRepo',
  fragments: [REPO_FRAGMENT],
};

/** The batched query of `shape` for `count` repositories, the i-th under `batchAlias(i)`. */
export function githubBatchQuery(shape: BatchShape, count: number): string {
  const variables: string[] = [];
  const selections: string[] = [];
  for (let index = 0; index < count; index += 1) {
    const i = String(index);
    variables.push(`$o${i}: String!, $n${i}: String!`);
    selections.push(
      `${batchAlias(index)}: repository(owner: $o${i}, name: $n${i}) {\n    ${shape.fields}\n  }`,
    );
  }
  if (shape.sharedVariables !== '') variables.push(shape.sharedVariables);
  return `query ${shape.operation}(${variables.join(', ')}) {\n  ${selections.join('\n  ')}\n}\n${shape.fragments.join('\n')}`;
}

export const GITHUB_BATCH_SHAPES = {
  backlog: BACKLOG_SHAPE,
  sprintBoard: SPRINT_BOARD_SHAPE,
  milestones: MILESTONES_SHAPE,
  rules: RULES_SHAPE,
} as const;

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
   * Issue numbers already read as issues (`owner/name#n`, lower-cased): reading their comments
   * skips the check that they are not pull requests. Writes always check.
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
      id: String(comment.databaseId),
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
      await fetchIssue(path, number);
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
      await fetchIssue(path, number);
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

    async readTaskBundle(path, number, options): Promise<TaskDetailBundle> {
      const { owner, name } = split(path);
      const what = issueWhat(path, number);
      const { data, errors } = await http.graphqlAnswer(
        GITHUB_TASK_BUNDLE_QUERY,
        {
          owner,
          name,
          number,
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
        },
        what,
      );
      // A missing issue, or a pull request, is a NOT_FOUND at `repository.issue`: the issue is
      // then null. Any other error fails the read.
      const missingIssue = (error: GraphqlErrorEntry): boolean =>
        error.type === 'NOT_FOUND' && error.path?.[0] === 'repository' && error.path[1] === 'issue';
      const refused = errors.filter((error) => !missingIssue(error));
      const repoData =
        typeof data === 'object' && data !== null && 'repository' in data ? data.repository : null;
      if (repoData === null || repoData === undefined) {
        if (refused.every((error) => error.type === 'NOT_FOUND')) {
          throw http.notFound(`${repoWhat(path)} not found on ${host}.`);
        }
        throw http.refused(what, refused);
      }
      if (refused.length > 0) throw http.refused(what, refused);
      const repo = http.parse(repoData, gqlTaskRepoSchema, what);
      const [labels, milestones] = await Promise.all([
        labelsFrom(repo),
        repo.milestones.pageInfo.hasNextPage
          ? client.listMilestones(path)
          : recordMilestonesFromGql(path, repo.milestones.nodes),
      ]);
      const base = {
        repository: gqlRepositoryOf(repo),
        file: repo.rulesFile?.text ?? null,
        ...(labels === undefined ? {} : { labels }),
        milestones,
      };
      const rawIssue = repo.issue;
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
      const timelineComplete =
        !rawIssue.timelineItems.pageInfo.hasNextPage &&
        !rawIssue.closedByPullRequestsReferences.pageInfo.hasNextPage;
      const [issue, comments, events] = await Promise.all([
        issueComplete(rawIssue) ? gqlSnapshot(path, rawIssue) : client.getIssue(path, number),
        rawIssue.comments.pageInfo.hasNextPage
          ? client.listComments(path, number)
          : rawIssue.comments.nodes.map(gqlCommentOf).sort(byCreation),
        timelineComplete
          ? timelineOf(rawIssue.timelineItems.nodes, rawIssue.closedByPullRequestsReferences.nodes)
          : Promise.all([
              client.listLabelEvents(path, number),
              client.listStateEvents(path, number),
              client.getLinkedChangeRequests(path, number),
            ]).then(([labelEvents, stateEvents, linkedChangeRequests]) => ({
              labelEvents,
              stateEvents,
              linkedChangeRequests,
            })),
      ]);
      return { ...base, issue, comments, ...events };
    },

    readMultiRepoBacklog(paths, options) {
      return runBatch(
        paths,
        GITHUB_BATCH_SHAPES.backlog,
        {
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
          includeMilestones: options.includeMilestones,
        },
        gqlBacklogRepoSchema,
        hydrateBacklogRepo,
      );
    },

    readMultiRepoSprintBoard(paths, options) {
      return runBatch(
        paths,
        GITHUB_BATCH_SHAPES.sprintBoard,
        {
          rulesExpr: `HEAD:${options.rulesFile}`,
          includeLabels: options.includeLabels,
          // `query` keeps the milestones whose title contains it: those of the team, the sprints
          // of every team without one. The titles are checked after.
          sprints: options.team ?? 'Sprint',
        },
        gqlSprintBoardRepoSchema,
        (path, repo) => hydrateSprintBoardRepo(path, repo, options.team),
      );
    },

    listMultiRepoMilestones(paths) {
      return runBatch(
        paths,
        GITHUB_BATCH_SHAPES.milestones,
        {},
        gqlMilestonesRepoSchema,
        async (path, repo) =>
          repo.milestones.pageInfo.hasNextPage
            ? client.listMilestones(path)
            : recordMilestonesFromGql(path, repo.milestones.nodes),
      );
    },

    readMultiRepoRules(paths, rulesFile) {
      return runBatch(
        paths,
        GITHUB_BATCH_SHAPES.rules,
        { rulesExpr: `HEAD:${rulesFile}` },
        gqlRulesRepoSchema,
        (_path, repo) =>
          Promise.resolve<RepoRulesRead>({
            repository: gqlRepositoryOf(repo),
            file: repo.rulesFile?.text ?? null,
          }),
      );
    },
  };

  /** Whether the bundle has every label and assignee of an issue. */
  function issueComplete(issue: GitHubGqlIssue): boolean {
    return !issue.labels.pageInfo.hasNextPage && !issue.assignees.pageInfo.hasNextPage;
  }

  /** The labels of a bundle, over REST when they did not fit; undefined when not asked. */
  async function labelsFrom(repo: {
    readonly nameWithOwner: string;
    readonly labels?:
      | {
          readonly pageInfo: { readonly hasNextPage: boolean };
          readonly nodes: readonly {
            readonly name: string;
            readonly color: string;
            readonly description?: string | null | undefined;
          }[];
        }
      | undefined;
  }): Promise<ForgeLabel[] | undefined> {
    if (repo.labels === undefined) return undefined;
    if (repo.labels.pageInfo.hasNextPage) return client.listLabels(repo.nameWithOwner);
    return repo.labels.nodes.map(labelOf);
  }

  /** Label events, state events and linked pull requests from a complete issue timeline. */
  function timelineOf(
    nodes: readonly GitHubGqlTimelineNode[],
    closingNodes: readonly z.output<typeof linkedPullRequestSchema>[],
  ): {
    labelEvents: ForgeLabelEvent[];
    stateEvents: ForgeStateEvent[];
    linkedChangeRequests: ForgeChangeRequest[];
  } {
    const labelEvents: ForgeLabelEvent[] = [];
    const stateEvents: ForgeStateEvent[] = [];
    const referencing: LinkedChangeRequestRead[] = [];
    for (const node of nodes) {
      if (node.__typename === 'LabeledEvent' || node.__typename === 'UnlabeledEvent') {
        labelEvents.push({
          label: node.label.name,
          action: node.__typename === 'LabeledEvent' ? 'added' : 'removed',
          actor: loginOf(node.actor),
          createdAt: node.createdAt,
        });
      } else if (node.__typename === 'ClosedEvent' || node.__typename === 'ReopenedEvent') {
        stateEvents.push({
          action: node.__typename === 'ClosedEvent' ? 'closed' : 'reopened',
          actor: loginOf(node.actor),
          createdAt: node.createdAt,
        });
      } else if (node.__typename === 'CrossReferencedEvent' && 'url' in node.source) {
        referencing.push(linkedRead(node.source));
      }
    }
    return {
      labelEvents: labelEvents.sort(byCreation),
      stateEvents: stateEvents.sort(byCreation),
      linkedChangeRequests: mergeLinkedChangeRequests(closingNodes.map(linkedRead), referencing),
    };
  }

  /**
   * Reads `shape` for every repository of `paths` with `runAliasedBatch`: at most
   * `GITHUB_BATCH_REPOS` repositories and `GITHUB_BATCH_NODE_BUDGET` nodes per query. A repository
   * fails alone when GitHub answers an error at its alias (NOT_FOUND: not found), when its part of
   * the answer is null or invalid, or when a list that did not fit fails over REST.
   */
  function runBatch<TRaw, TOut>(
    paths: readonly string[],
    shape: (typeof GITHUB_BATCH_SHAPES)[keyof typeof GITHUB_BATCH_SHAPES],
    sharedVariables: Record<string, unknown>,
    schema: z.ZodType<TRaw>,
    hydrate: (path: string, raw: TRaw) => Promise<TOut>,
  ): Promise<ReadonlyMap<string, RepoBatchItem<TOut>>> {
    const unitCost = githubNodeCount(githubBatchQuery(shape, 1), sharedVariables);
    return runAliasedBatch<string, TOut>({
      units: paths,
      keyOf: (path) => path,
      maxUnits: GITHUB_BATCH_REPOS,
      costOf: () => unitCost,
      budget: GITHUB_BATCH_NODE_BUDGET,
      send: (units) => {
        const variables: Record<string, unknown> = { ...sharedVariables };
        units.forEach((path, index) => {
          // A path that is not owner/name answers "not found" for its repository alone.
          const [owner = '', name = ''] = path.split('/');
          variables[`o${String(index)}`] = owner;
          variables[`n${String(index)}`] = name;
        });
        return http.graphqlAnswer(
          compactQuery(githubBatchQuery(shape, units.length)),
          variables,
          `Repositories ${units.join(', ')}`,
        );
      },
      read: async (path, raw, errors) => {
        // Validates the path only: one that is not owner/name fails as not found, whatever GitHub
        // answered for the empty owner and name it was sent as.
        split(path);
        const refused = errors.filter((error) => error.type !== 'NOT_FOUND');
        if (refused.length > 0) throw http.refused(repoWhat(path), refused);
        if (raw === null) throw http.notFound(`${repoWhat(path)} not found on ${host}.`);
        return hydrate(path, http.parse(raw, schema, repoWhat(path)));
      },
      refused: (errors) => http.refused(`repositories ${paths.join(', ')}`, errors),
    });
  }

  /**
   * The open issues of a backlog bundle, followed by those of the next pages, read by cursor. Null
   * when a page gives no cursor to go on with.
   */
  async function allOpenIssues(
    path: string,
    first: z.output<typeof gqlBacklogRepoSchema>['openIssues'],
  ): Promise<GitHubGqlIssue[] | null> {
    const issues = [...first.nodes];
    let { pageInfo } = first;
    while (pageInfo.hasNextPage) {
      const cursor = pageInfo.endCursor;
      if (cursor === null || cursor === undefined) return null;
      const { owner, name } = split(path);
      const next: z.output<typeof gqlOpenIssuesPageSchema> = await http.graphql(
        compactQuery(GITHUB_OPEN_ISSUES_PAGE_QUERY),
        { owner, name, cursor },
        repoWhat(path),
        gqlOpenIssuesPageSchema,
      );
      issues.push(...next.repository.issues.nodes);
      pageInfo = next.repository.issues.pageInfo;
    }
    return issues;
  }

  /**
   * The open issues of a backlog bundle: those it read, then the next pages by cursor. When one of
   * them has more labels or assignees than the bundle reads, the list is read over REST.
   */
  async function backlogIssues(
    path: string,
    first: z.output<typeof gqlBacklogRepoSchema>['openIssues'],
  ): Promise<IssueSnapshot[]> {
    const issues = await allOpenIssues(path, first);
    if (issues === null || !issues.every(issueComplete)) return client.listOpenIssues(path);
    return issues.map((issue) => gqlSnapshot(path, issue));
  }

  async function hydrateBacklogRepo(
    path: string,
    repo: z.output<typeof gqlBacklogRepoSchema>,
  ): Promise<RepoBacklogBundle> {
    const [labels, milestones, openIssues] = await Promise.all([
      labelsFrom(repo),
      repo.milestones === undefined
        ? undefined
        : repo.milestones.pageInfo.hasNextPage
          ? client.listMilestones(path)
          : recordMilestonesFromGql(path, repo.milestones.nodes),
      backlogIssues(path, repo.openIssues),
    ]);
    return {
      repository: gqlRepositoryOf(repo),
      file: repo.rulesFile?.text ?? null,
      ...(labels === undefined ? {} : { labels }),
      ...(milestones === undefined ? {} : { milestones }),
      openIssues,
    };
  }

  async function hydrateSprintBoardRepo(
    path: string,
    repo: z.output<typeof gqlSprintBoardRepoSchema>,
    team: string | null,
  ): Promise<RepoSprintBoardBundle> {
    const [labels, milestones] = await Promise.all([
      labelsFrom(repo),
      repo.milestones.pageInfo.hasNextPage
        ? client.listMilestones(path)
        : recordMilestonesFromGql(path, repo.milestones.nodes),
    ]);
    // A milestone whose issues did not all fit is left out: its issues are read over REST.
    const milestoneIssues: Record<string, readonly IssueWithComments[]> = {};
    for (const milestone of repo.openMilestones.nodes) {
      // Another team's sprint (or a title that only contains the team key) is not read.
      if (parseSprintMilestoneTitle(milestone.title, team) === null) continue;
      const { issues } = milestone;
      if (issues.pageInfo.hasNextPage || !issues.nodes.every(issueComplete)) continue;
      milestoneIssues[milestone.title] = issues.nodes.map((issue) => ({
        issue: gqlSnapshot(path, issue),
        // Comments that did not fit are read by the caller, with its limit on concurrent reads.
        comments: issue.comments.pageInfo.hasNextPage
          ? null
          : issue.comments.nodes.map(gqlCommentOf).sort(byCreation),
      }));
    }
    return {
      repository: gqlRepositoryOf(repo),
      file: repo.rulesFile?.text ?? null,
      ...(labels === undefined ? {} : { labels }),
      milestones,
      milestoneIssues,
    };
  }

  return client;
}

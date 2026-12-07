import type {
  ForgeChangeRequest,
  ForgeClient,
  ForgeComment,
  ForgeLabel,
  ForgeLabelEvent,
  ForgeMilestone,
  ForgeOpenChangeRequest,
  ForgeReaction,
  ForgeStateEvent,
  IssueSnapshot,
  LinkedChangeRequestRead,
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
  issueSchema,
  labelSchema,
  linkedPullRequestSchema,
  loginOf,
  milestoneSchema,
  openPullRequestsSchema,
  reactionSchema,
  referencingPullRequestsSchema,
  repositorySchema,
  stateEventsSchema,
  timelineSchema,
  userSchema,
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

/** Time of day sent with a milestone due date: GitHub stores a date, shifted to US Pacific. */
const DUE_ON_TIME = 'T12:00:00Z';

const TIMELINE_QUERY = `query IssueTimeline($owner: String!, $name: String!, $number: Int!, $cursor: String) {
  repository(owner: $owner, name: $name) {
    issue(number: $number) {
      createdAt
      lastEditedAt
      timelineItems(first: 100, after: $cursor, itemTypes: [RENAMED_TITLE_EVENT, LABELED_EVENT, UNLABELED_EVENT]) {
        pageInfo { hasNextPage endCursor }
        nodes {
          __typename
          ... on RenamedTitleEvent { createdAt }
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

interface Timeline {
  readonly createdAt: string;
  readonly lastEditedAt: string | null;
  readonly nodes: readonly TimelineNode[];
}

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
      approvalReactionCount: issue.reactions?.['+1'] ?? null,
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
    return milestones;
  }

  /**
   * The milestone titled `title`, null when the repository has none. A cached number can be stale
   * (the milestone was deleted, or renamed and replaced by a new one with that title): it is read
   * again first, and the whole list is reloaded on a miss or a mismatch.
   */
  async function findMilestone(path: string, title: string): Promise<GitHubMilestone | null> {
    const cached = milestoneCache.get(path)?.get(title);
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
    return issue;
  }

  async function listIssues(path: string, query: string): Promise<IssueSnapshot[]> {
    const { prefix } = split(path);
    const issues = await http.restAll(
      `${prefix}/issues?${query}&${PAGE}`,
      `Issues of ${path}`,
      issueSchema,
    );
    return issues.filter((issue) => issue.pull_request === undefined).map(snapshot);
  }

  async function timeline(path: string, number: number): Promise<Timeline> {
    const { owner, name } = split(path);
    const nodes: TimelineNode[] = [];
    let cursor: string | null = null;
    let issue: z.output<typeof timelineSchema>['repository']['issue'];
    do {
      const data: z.output<typeof timelineSchema> = await http.graphql(
        TIMELINE_QUERY,
        { owner, name, number, cursor },
        issueWhat(path, number),
        timelineSchema,
      );
      issue = data.repository.issue;
      nodes.push(...issue.timelineItems.nodes);
      const { pageInfo } = issue.timelineItems;
      cursor = pageInfo.hasNextPage ? pageInfo.endCursor : null;
    } while (cursor !== null);
    // createdAt and lastEditedAt come with every page: the last one is the freshest.
    return { createdAt: issue.createdAt, lastEditedAt: issue.lastEditedAt, nodes };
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

  return {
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
      const milestone = await findMilestone(path, milestoneTitle);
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
          const milestone = await findMilestone(path, update.milestone);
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
      // The comments endpoint answers for a pull request too: fetchIssue refuses it.
      const [, comments] = await Promise.all([
        fetchIssue(path, number),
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

    async listApprovalReactions(path, number): Promise<ForgeReaction[]> {
      const { prefix } = split(path);
      // The reactions endpoint answers for a pull request too: fetchIssue refuses it.
      const [, reactions] = await Promise.all([
        fetchIssue(path, number),
        http.restAll(
          `${prefix}/issues/${String(number)}/reactions?content=%2B1&${PAGE}`,
          issueWhat(path, number),
          reactionSchema,
        ),
      ]);
      return reactions
        .filter((reaction) => reaction.content === '+1')
        .map((reaction) => ({ user: loginOf(reaction.user), createdAt: reaction.created_at }))
        .sort(byCreation);
    },

    async addApproval(path, number) {
      const { prefix } = split(path);
      await fetchIssue(path, number);
      // Answers 200 with the existing reaction when the user already gave it.
      await http.restParsed(
        {
          method: 'POST',
          path: `${prefix}/issues/${String(number)}/reactions`,
          body: { content: '+1' },
        },
        issueWhat(path, number),
        reactionSchema,
      );
    },

    async removeApproval(path, number) {
      const { prefix } = split(path);
      // fetchIssue refuses a pull request before any reaction is deleted.
      const [, me, reactions] = await Promise.all([
        fetchIssue(path, number),
        http.restParsed({ path: '/user' }, 'The current user', userSchema),
        http.restAll(
          `${prefix}/issues/${String(number)}/reactions?content=%2B1&${PAGE}`,
          issueWhat(path, number),
          reactionSchema,
        ),
      ]);
      const mine = reactions.filter(
        (reaction) =>
          reaction.content === '+1' &&
          loginOf(reaction.user).toLowerCase() === me.login.toLowerCase(),
      );
      for (const reaction of mine) {
        try {
          await http.rest(
            {
              method: 'DELETE',
              path: `${prefix}/issues/${String(number)}/reactions/${String(reaction.id)}`,
            },
            issueWhat(path, number),
          );
        } catch (error) {
          // Removed elsewhere since the list was read.
          if (!(error instanceof ForgeNotFoundError)) throw error;
        }
      }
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

    async getTextChangedAt(path, number) {
      const { createdAt, lastEditedAt, nodes } = await timeline(path, number);
      const changes = [createdAt];
      if (lastEditedAt !== null) changes.push(lastEditedAt);
      for (const node of nodes) {
        if (node.__typename === 'RenamedTitleEvent') changes.push(node.createdAt);
      }
      return changes.reduce((a, b) => (Date.parse(b) > Date.parse(a) ? b : a));
    },

    async listLabelEvents(path, number): Promise<ForgeLabelEvent[]> {
      const { nodes } = await timeline(path, number);
      const events: ForgeLabelEvent[] = [];
      for (const node of nodes) {
        if (node.__typename === 'RenamedTitleEvent') continue;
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
      const milestone = await findMilestone(path, title);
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
  };
}

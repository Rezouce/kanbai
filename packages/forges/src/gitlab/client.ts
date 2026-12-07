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
  type ForgeStateEvent,
  type ForgeUser,
  type IssueSnapshot,
  type LinkedChangeRequestRead,
} from '@kanbai/core';
import { z } from 'zod';
import { normalizeHost, resolveHost } from '../auth/host.js';
import { getToken as defaultGetToken } from '../auth/token.js';
import type { RetryOptions } from '../retry.js';
import { GitLabHttp, type FetchLike } from './http.js';
import {
  awardEmojiSchema,
  closingIssueSchema,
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
  type GitLabIssue,
  type GitLabMergeRequest,
  type GitLabMilestone,
  type GitLabNote,
  type GitLabUser,
} from './schemas.js';
import { isContentChangeNote } from './system-notes.js';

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

/** Award emoji name of a 👍. */
const THUMBS_UP = 'thumbsup';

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

const latest = (timestamps: readonly string[]): string =>
  timestamps.reduce((a, b) => (Date.parse(b) > Date.parse(a) ? b : a));

const byTime = (a: { createdAt: string }, b: { createdAt: string }): number =>
  Date.parse(a.createdAt) - Date.parse(b.createdAt);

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
      approvalReactionCount: issue.upvotes ?? null,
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
    const inherited = await http.all(`${project(path)}/milestones`, milestoneSchema, {
      title,
      include_ancestors: 'true',
    });
    if (inherited.some((candidate) => candidate.title === title)) {
      throw notFound(
        `Milestone "${title}" of ${path} on GitLab at ${host} belongs to a parent group: KanbAI only uses project milestones. Rename the group milestone to free the title.`,
      );
    }
    throw notFound(`Milestone "${title}" not found in ${path} on GitLab at ${host}.`);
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

  return {
    forge: 'gitlab',
    host,
    supportsUploads: true,

    async getCurrentUser() {
      return userOf(await http.json('GET', '/user', userSchema));
    },

    async getRepository(path) {
      const repo = await http.json('GET', project(path), projectSchema);
      return {
        path: repo.path_with_namespace,
        defaultBranch: repo.default_branch ?? '',
        webUrl: repo.web_url,
      };
    },

    async readFile(path, filePath) {
      const repo = await http.json('GET', project(path), projectSchema);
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

    async listApprovalReactions(path, number) {
      const emojis = await http.all(`${issuePath(path, number)}/award_emoji`, awardEmojiSchema);
      return emojis
        .filter((emoji) => emoji.name === THUMBS_UP)
        .map((emoji) => ({ user: emoji.user.username, createdAt: emoji.created_at }))
        .sort(byTime);
    },

    async addApproval(path, number) {
      const [me, emojis] = await Promise.all([
        http.json('GET', '/user', userSchema),
        http.all(`${issuePath(path, number)}/award_emoji`, awardEmojiSchema),
      ]);
      // GitLab refuses a second award of the same emoji by the same user.
      if (emojis.some((emoji) => emoji.name === THUMBS_UP && emoji.user.id === me.id)) return;
      await http.json('POST', `${issuePath(path, number)}/award_emoji`, awardEmojiSchema, {
        body: { name: THUMBS_UP },
      });
    },

    async removeApproval(path, number) {
      const [me, emojis] = await Promise.all([
        http.json('GET', '/user', userSchema),
        http.all(`${issuePath(path, number)}/award_emoji`, awardEmojiSchema),
      ]);
      const mine = emojis.filter((emoji) => emoji.name === THUMBS_UP && emoji.user.id === me.id);
      for (const emoji of mine) {
        try {
          await http.delete(`${issuePath(path, number)}/award_emoji/${String(emoji.id)}`);
        } catch (error) {
          // Removed elsewhere since the list was read.
          if (!(error instanceof ForgeNotFoundError)) throw error;
        }
      }
    },

    async listAssignableUsers(path) {
      const users = await http.all(`${project(path)}/users`, userSchema);
      return users.map(userOf).sort((a, b) => a.login.localeCompare(b.login));
    },

    async getTextChangedAt(path, number) {
      const [issue, notes] = await Promise.all([
        http.json('GET', issuePath(path, number), issueSchema),
        issueNotes(path, number),
      ]);
      return latest([
        issue.created_at,
        ...notes
          .filter((note) => note.system && isContentChangeNote(note.body))
          .map((note) => note.created_at),
      ]);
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
      const created = await http.json('POST', `${project(path)}/milestones`, milestoneSchema, {
        body,
      });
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
  };
}

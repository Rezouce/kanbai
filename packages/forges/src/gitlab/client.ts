import {
  createLimiter,
  isStoryPointsLabel,
  ForgeError,
  ForgeNotFoundError,
  type ForgeClient,
  type ForgeComment,
  type ForgeLabel,
  type ForgeLabelEvent,
  type ForgeMilestone,
  type ForgeOpenChangeRequest,
  type ForgeStateEvent,
  type ForgeUser,
  type IssueSnapshot,
} from '@kanbai/core';
import { z } from 'zod';
import { normalizeHost, resolveHost } from '../auth/host.js';
import { getToken as defaultGetToken } from '../auth/token.js';
import { GitLabHttp, type FetchLike } from './http.js';
import {
  awardEmojiSchema,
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
const APPROVALS_CONCURRENCY = 4;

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
  });

  // Approvals reads of every repository of the host share one limit.
  const approvalsLimit = createLimiter(APPROVALS_CONCURRENCY);
  // Login → user id, for assignees. Users do not change ids, so the cache lives with the client.
  const userIds = new Map<string, Promise<number>>();
  // Milestone title → id, per repository. Refreshed once when a title is not found.
  const milestoneIds = new Map<string, Map<string, number>>();

  const project = (path: string): string => `/projects/${projectId(path)}`;
  const issuePath = (path: string, number: number): string =>
    `${project(path)}/issues/${String(number)}`;

  const notFound = (message: string): ForgeNotFoundError =>
    new ForgeNotFoundError(message, http.context(404));

  function userOf(user: GitLabUser): ForgeUser {
    return { login: user.username, name: user.name ?? null, avatarUrl: user.avatar_url ?? '' };
  }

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
          if (!user) throw notFound(`User ${login} not found on GitLab at ${host}.`);
          return user.id;
        });
      userIds.set(login, id);
      id.catch(() => {
        if (userIds.get(login) === id) userIds.delete(login);
      });
    }
    return id;
  }

  async function fetchMilestones(path: string): Promise<GitLabMilestone[]> {
    const milestones = await http.all(`${project(path)}/milestones`, milestoneSchema);
    milestoneIds.set(path, new Map(milestones.map((milestone) => [milestone.title, milestone.id])));
    return milestones;
  }

  /**
   * Runs `write`, an issue update, with the id of the milestone titled `title`. A cached id can be
   * stale (the milestone was deleted, or renamed and replaced): GitLab then silently drops the
   * unknown `milestone_id`, or assigns the renamed milestone. Both are visible in the result and
   * corrected by the next write, so when the result does not carry `title`, the ids are read
   * again and `write` runs once more.
   */
  async function withMilestone<T>(
    path: string,
    title: string,
    write: (id: number) => Promise<T>,
    titleOf: (result: T) => string | null,
  ): Promise<T> {
    const cached = milestoneIds.get(path)?.get(title);
    if (cached !== undefined) {
      try {
        const result = await write(cached);
        if (titleOf(result) === title) return result;
      } catch (error) {
        if (!(error instanceof ForgeNotFoundError)) throw error;
      }
    }
    await fetchMilestones(path);
    const id = milestoneIds.get(path)?.get(title);
    if (id === undefined) {
      throw notFound(`Milestone "${title}" not found in ${path} on GitLab at ${host}.`);
    }
    const result = await write(id);
    const got = titleOf(result);
    if (got !== title) {
      throw new ForgeError(
        `GitLab at ${host} did not set the milestone "${title}" in ${path} (it answered ${got === null ? 'no milestone' : `"${got}"`}).`,
        http.context(200),
      );
    }
    return result;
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
      return issues.map(snapshot);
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
        const updated = await withMilestone(
          path,
          milestone,
          (id) => putIssue(path, number, { ...body, milestone_id: id }),
          (issue) => issue.milestone?.title ?? null,
        );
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

    async getContentChangedAt(path, number) {
      const [issue, notes, events] = await Promise.all([
        http.json('GET', issuePath(path, number), issueSchema),
        issueNotes(path, number),
        labelEvents(path, number),
      ]);
      return latest([
        issue.created_at,
        ...notes
          .filter((note) => note.system && isContentChangeNote(note.body))
          .map((note) => note.created_at),
        ...events
          .filter((event) => isStoryPointsLabel(event.label))
          .map((event) => event.createdAt),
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
      return (await fetchMilestones(path)).map(milestoneOf);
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
      milestoneIds.get(path)?.set(created.title, created.id);
      return milestoneOf(created);
    },

    async updateMilestone(path, title, update) {
      const body: Record<string, unknown> = {};
      if (update.description !== undefined) body['description'] = update.description;
      if (update.dueDate !== undefined) body['due_date'] = update.dueDate;
      if (update.state !== undefined) {
        body['state_event'] = update.state === 'closed' ? 'close' : 'activate';
      }
      // Looked up afresh, never from the cache: a cached id may now belong to a renamed
      // milestone, and the write would change it before any check could notice.
      const matching = await http.all(`${project(path)}/milestones`, milestoneSchema, { title });
      const milestone = matching.find((candidate) => candidate.title === title);
      if (!milestone) {
        throw notFound(`Milestone "${title}" not found in ${path} on GitLab at ${host}.`);
      }
      milestoneIds.get(path)?.set(title, milestone.id);
      const updated = await http.json(
        'PUT',
        `${project(path)}/milestones/${String(milestone.id)}`,
        milestoneSchema,
        { body },
      );
      return milestoneOf(updated);
    },

    async getClosingChangeRequests(path, number) {
      const requests = await http.all(`${issuePath(path, number)}/closed_by`, mergeRequestSchema);
      // `closed_by` also lists merge requests closed without being merged: they will never close
      // the issue.
      return requests
        .filter((request) => request.state !== 'closed')
        .map((request) => ({
          url: request.web_url,
          merged: request.state === 'merged',
        }));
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
          approvalsLimit(async (): Promise<ForgeOpenChangeRequest> => {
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
      return { name, url: `https://${host}/${path}${upload.url}`, markdown: upload.markdown };
    },
  };
}

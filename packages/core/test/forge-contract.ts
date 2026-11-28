/*
 * The contract every `ForgeClient` honours, written once and run against the fake forge and
 * against each forge adapter (with recorded HTTP fixtures).
 *
 * The suite reads one scenario, `forgeContractSeed()`. The fake forge runs it from that seed; an
 * adapter runs it from fixtures that record what the forge returns for the same scenario. Only
 * behaviours that fixtures can express are checked: reads, and writes whose result the forge
 * returns. Stateful sequences (write, then read back) stay in each client's own tests.
 *
 * Timestamps are compared as instants (`Date.parse`), since forges differ in ISO 8601 spelling
 * (`2026-11-01T09:00:00Z`, `2026-11-01T09:00:00.000Z`).
 */
import { describe, expect, it } from 'vitest';
import type { ForgeKind } from '../src/domain/types.js';
import { ForgeNotFoundError } from '../src/forge/errors.js';
import type { FakeForgeSeed } from '../src/forge/fake-forge-seed.js';
import type { ForgeClient } from '../src/forge/forge-client.js';

/** The client under test and the path of the scenario repository on it. */
export interface ForgeContractTarget {
  readonly client: ForgeClient;
  /** Path of the scenario repository (`acme/api`, `group/sub/web`). */
  readonly path: string;
}

/** Content of `.kanbai.yaml` in the scenario repository. */
export const CONTRACT_KANBAI_YAML =
  'version: 1\ntypes:\n  bugfix: { approvals: 2, storyPoints: required }\n';

/** Body of issue #1 in the scenario. */
export const CONTRACT_ISSUE_BODY =
  '<!-- kanbai:task v1 -->\n## Description\n\nLimit login attempts.\n\n## Definition of Done\n\n- [ ] Five attempts per minute\n';

/** A repository path that does not exist on the forge. */
export const CONTRACT_MISSING_PATH = 'nobody/missing';

/** An issue number that does not exist in the scenario repository. */
export const CONTRACT_MISSING_ISSUE = 99;

/**
 * The scenario, as a fake forge seed for the repository `path` on `host`:
 *
 * - current user `alice` ("Alice Doe"), other users `bob` and `carol`;
 * - default branch `main`, file `.kanbai.yaml`, no `missing.txt`;
 * - milestones `Sprint 0` (closed, due 2026-11-02) and `Sprint 1` (open);
 * - issue #1, open, by alice, labels `type:bugfix` and `sp:3`, assigned to bob, in `Sprint 1`,
 *   two comments, 👍 from bob and carol; its estimate changed from `sp:5` to `sp:3` on
 *   2026-11-03T10:00:00Z (its last content change), and `blocked` was added and removed later;
 * - issue #2, open, by bob, no label, assignee nor milestone;
 * - issue #3, closed, by alice, in `Sprint 1`, closed by a merged pull/merge request.
 */
export function forgeContractSeed(forge: ForgeKind, host: string, path: string): FakeForgeSeed {
  return {
    forge,
    host,
    currentUser: { login: 'alice', name: 'Alice Doe', avatarUrl: `https://${host}/avatars/alice` },
    users: [
      { login: 'bob', name: 'Bob', avatarUrl: `https://${host}/avatars/bob` },
      { login: 'carol', name: 'Carol', avatarUrl: `https://${host}/avatars/carol` },
    ],
    repos: [
      {
        path,
        defaultBranch: 'main',
        files: { '.kanbai.yaml': CONTRACT_KANBAI_YAML },
        labels: [
          { name: 'type:bugfix', color: '#1d76db', description: 'Task type' },
          { name: 'blocked', color: '#e11d21', description: 'Blocked' },
        ],
        milestones: [
          {
            title: 'Sprint 0',
            state: 'closed',
            description: 'Started on 2026-10-19. Closed on 2026-11-02.',
            dueDate: '2026-11-02',
          },
          { title: 'Sprint 1', state: 'open', description: 'Started on 2026-11-02.' },
        ],
        issues: [
          {
            number: 1,
            title: 'Add login rate limit',
            body: CONTRACT_ISSUE_BODY,
            labels: ['type:bugfix', 'sp:3'],
            assignees: ['bob'],
            author: 'alice',
            milestone: 'Sprint 1',
            createdAt: '2026-11-01T09:00:00Z',
            comments: [
              { author: 'bob', body: 'Looks good.', createdAt: '2026-11-02T08:30:00Z' },
              { author: 'alice', body: 'Started.', createdAt: '2026-11-02T09:00:00Z' },
            ],
            reactions: [
              { user: 'bob', createdAt: '2026-11-02T08:00:00Z' },
              { user: 'carol', createdAt: '2026-11-04T08:00:00Z' },
            ],
            labelEvents: [
              {
                label: 'type:bugfix',
                action: 'added',
                actor: 'alice',
                createdAt: '2026-11-01T09:00:00Z',
              },
              { label: 'sp:5', action: 'added', actor: 'alice', createdAt: '2026-11-01T09:00:00Z' },
              {
                label: 'sp:5',
                action: 'removed',
                actor: 'carol',
                createdAt: '2026-11-03T10:00:00Z',
              },
              { label: 'sp:3', action: 'added', actor: 'carol', createdAt: '2026-11-03T10:00:00Z' },
              {
                label: 'blocked',
                action: 'added',
                actor: 'bob',
                createdAt: '2026-11-04T09:00:00Z',
              },
              {
                label: 'blocked',
                action: 'removed',
                actor: 'bob',
                createdAt: '2026-11-05T09:00:00Z',
              },
            ],
          },
          {
            number: 2,
            title: 'Write the README',
            author: 'bob',
            createdAt: '2026-11-05T09:00:00Z',
          },
          {
            number: 3,
            title: 'Fix the build',
            state: 'closed',
            labels: ['type:bugfix', 'sp:1'],
            author: 'alice',
            milestone: 'Sprint 1',
            createdAt: '2026-11-01T10:00:00Z',
          },
        ],
        pullRequests: [{ state: 'merged', milestone: 'Sprint 1', closes: [3] }],
      },
    ],
  };
}

const instant = (timestamp: string): number => Date.parse(timestamp);

/**
 * Registers the contract suite. `setup` runs before each test and returns a client serving the
 * scenario of `forgeContractSeed()`.
 */
export function describeForgeContract(
  name: string,
  setup: () => ForgeContractTarget | Promise<ForgeContractTarget>,
): void {
  describe(`ForgeClient contract: ${name}`, () => {
    it('returns the current user', async () => {
      const { client } = await setup();
      const user = await client.getCurrentUser();
      expect(user.login).toBe('alice');
      expect(user.name).toBe('Alice Doe');
    });

    it('returns the repository, and refuses an unknown one', async () => {
      const { client, path } = await setup();
      const repo = await client.getRepository(path);
      expect(repo.path).toBe(path);
      expect(repo.defaultBranch).toBe('main');
      expect(repo.webUrl).toMatch(/^https:\/\//);
      await expect(client.getRepository(CONTRACT_MISSING_PATH)).rejects.toBeInstanceOf(
        ForgeNotFoundError,
      );
    });

    it('reads a file of the default branch, null when absent', async () => {
      const { client, path } = await setup();
      expect(await client.readFile(path, '.kanbai.yaml')).toBe(CONTRACT_KANBAI_YAML);
      expect(await client.readFile(path, 'missing.txt')).toBeNull();
    });

    it('lists the open issues with their fields', async () => {
      const { client, path } = await setup();
      const issues = await client.listOpenIssues(path);
      expect(issues.map((issue) => issue.number).sort((a, b) => a - b)).toEqual([1, 2]);

      const first = issues.find((issue) => issue.number === 1);
      expect(first).toMatchObject({
        title: 'Add login rate limit',
        body: CONTRACT_ISSUE_BODY,
        state: 'open',
        authorLogin: 'alice',
        milestone: 'Sprint 1',
      });
      expect([...(first?.labels ?? [])].sort()).toEqual(['sp:3', 'type:bugfix']);
      expect(first?.assignees.map((user) => user.login)).toEqual(['bob']);
      expect(instant(first?.createdAt ?? '')).toBe(instant('2026-11-01T09:00:00Z'));
      expect(first?.webUrl).toMatch(/^https:\/\/.*1$/);

      const second = issues.find((issue) => issue.number === 2);
      expect(second).toMatchObject({
        title: 'Write the README',
        body: '',
        labels: [],
        assignees: [],
        authorLogin: 'bob',
        milestone: null,
      });
    });

    it('returns an issue, and refuses an unknown one', async () => {
      const { client, path } = await setup();
      const issue = await client.getIssue(path, 3);
      expect(issue).toMatchObject({ number: 3, title: 'Fix the build', state: 'closed' });
      await expect(client.getIssue(path, CONTRACT_MISSING_ISSUE)).rejects.toBeInstanceOf(
        ForgeNotFoundError,
      );
    });

    it('lists the issues of a milestone, open and closed, empty for an unknown one', async () => {
      const { client, path } = await setup();
      const issues = await client.listIssuesByMilestone(path, 'Sprint 1');
      expect(issues.map((issue) => issue.number).sort((a, b) => a - b)).toEqual([1, 3]);
      expect(await client.listIssuesByMilestone(path, 'Sprint 9')).toEqual([]);
    });

    it('lists the labels of the repository', async () => {
      const { client, path } = await setup();
      const labels = await client.listLabels(path);
      expect(labels).toContainEqual({
        name: 'type:bugfix',
        color: '#1d76db',
        description: 'Task type',
      });
      for (const label of labels) expect(label.color).toMatch(/^#[0-9a-f]{6}$/);
    });

    it('lists the comments of an issue, oldest first', async () => {
      const { client, path } = await setup();
      const comments = await client.listComments(path, 1);
      expect(comments.map(({ author, body }) => ({ author, body }))).toEqual([
        { author: 'bob', body: 'Looks good.' },
        { author: 'alice', body: 'Started.' },
      ]);
      expect(instant(comments[0]?.createdAt ?? '')).toBe(instant('2026-11-02T08:30:00Z'));
      for (const comment of comments) expect(comment.id).not.toBe('');
      expect(new Set(comments.map((comment) => comment.id)).size).toBe(comments.length);
    });

    it('lists the 👍 of an issue, oldest first', async () => {
      const { client, path } = await setup();
      const reactions = await client.listApprovalReactions(path, 1);
      expect(reactions.map(({ user, createdAt }) => ({ user, at: instant(createdAt) }))).toEqual([
        { user: 'bob', at: instant('2026-11-02T08:00:00Z') },
        { user: 'carol', at: instant('2026-11-04T08:00:00Z') },
      ]);
      expect(await client.listApprovalReactions(path, 2)).toEqual([]);
    });

    it('dates the last content change: creation, or the last sp:* label change', async () => {
      const { client, path } = await setup();
      expect(instant(await client.getContentChangedAt(path, 1))).toBe(
        instant('2026-11-03T10:00:00Z'),
      );
      expect(instant(await client.getContentChangedAt(path, 2))).toBe(
        instant('2026-11-05T09:00:00Z'),
      );
    });

    it('lists the label events of an issue, oldest first', async () => {
      const { client, path } = await setup();
      const events = await client.listLabelEvents(path, 1);
      expect(
        events.map(({ label, action, actor, createdAt }) => ({
          label,
          action,
          actor,
          at: instant(createdAt),
        })),
      ).toEqual([
        {
          label: 'type:bugfix',
          action: 'added',
          actor: 'alice',
          at: instant('2026-11-01T09:00:00Z'),
        },
        { label: 'sp:5', action: 'added', actor: 'alice', at: instant('2026-11-01T09:00:00Z') },
        { label: 'sp:5', action: 'removed', actor: 'carol', at: instant('2026-11-03T10:00:00Z') },
        { label: 'sp:3', action: 'added', actor: 'carol', at: instant('2026-11-03T10:00:00Z') },
        { label: 'blocked', action: 'added', actor: 'bob', at: instant('2026-11-04T09:00:00Z') },
        { label: 'blocked', action: 'removed', actor: 'bob', at: instant('2026-11-05T09:00:00Z') },
      ]);
    });

    it('lists the milestones, open and closed', async () => {
      const { client, path } = await setup();
      const milestones = await client.listMilestones(path);
      const byTitle = new Map(milestones.map((milestone) => [milestone.title, milestone]));
      expect([...byTitle.keys()].sort()).toEqual(['Sprint 0', 'Sprint 1']);
      expect(byTitle.get('Sprint 0')).toMatchObject({
        state: 'closed',
        description: 'Started on 2026-10-19. Closed on 2026-11-02.',
        dueDate: '2026-11-02',
      });
      expect(byTitle.get('Sprint 1')).toMatchObject({
        state: 'open',
        description: 'Started on 2026-11-02.',
      });
      expect(byTitle.get('Sprint 1')?.dueDate).toBeUndefined();
    });

    it('returns the change requests that close an issue', async () => {
      const { client, path } = await setup();
      const closing = await client.getClosingChangeRequests(path, 3);
      expect(closing).toHaveLength(1);
      expect(closing[0]?.merged).toBe(true);
      expect(closing[0]?.url).toMatch(/^https:\/\//);
      expect(await client.getClosingChangeRequests(path, 2)).toEqual([]);
    });

    it('creates an issue authored by the current user', async () => {
      const { client, path } = await setup();
      const issue = await client.createIssue(path, {
        title: 'New task',
        body: 'Body',
        labels: ['type:bugfix'],
        assignee: 'bob',
      });
      expect(issue.number).toBeGreaterThan(3);
      expect(issue).toMatchObject({
        title: 'New task',
        body: 'Body',
        state: 'open',
        labels: ['type:bugfix'],
        authorLogin: 'alice',
        milestone: null,
      });
      expect(issue.assignees.map((user) => user.login)).toEqual(['bob']);
    });

    it('posts a comment as the current user', async () => {
      const { client, path } = await setup();
      const comment = await client.createComment(path, 2, 'Hello.');
      expect(comment).toMatchObject({ author: 'alice', body: 'Hello.' });
      expect(comment.id).not.toBe('');
    });
  });
}

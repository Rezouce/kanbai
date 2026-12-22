import { describe, expect, it, vi } from 'vitest';
import { emptyUserConfig, type UserConfig, type UserConfigStore } from '../config/user-config.js';
import { formatIssueBody } from '../domain/issue-body.js';
import { formatStartComment } from '../domain/sprint-records.js';
import type { RepoRef, TaskRef } from '../domain/types.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import {
  FAKE_GITLAB_DEFAULT_STATUSES,
  type FakeIssueSeed,
  type FakeStatusSeed,
} from '../forge/fake-forge-seed.js';
import { createRepositoryService } from './repositories.js';
import { createSprintService } from './sprints.js';
import { createTaskReadService } from './tasks-read.js';
import { createTaskWorkflowService } from './tasks-workflow.js';

/*
 * Native statuses (GitLab work item status, Premium): KanbAI writes and reads the In progress
 * status there instead of `status:in-progress`. A GitLab Free project (no status) and a GitHub
 * repository keep the label. See docs/forge-conventions.md, "Native status".
 */

const RULES_YAML = `version: 1
types:
  bugfix: { storyPoints: optional }
`;

const APP: RepoRef = { forge: 'gitlab', host: 'gitlab.com', path: 'group/app' };
const START = '2026-11-02T09:00:00.000Z';
const HOUR = 3_600_000;
const BODY = formatIssueBody({ description: '', definitionOfDone: ['Done'] });
const LABELS = ['type:bugfix'];

/** A group lifecycle of its own: several In progress statuses, none named In progress. */
const CUSTOM_STATUSES: readonly FakeStatusSeed[] = [
  { name: 'New', category: 'triage' },
  { name: 'Ready', category: 'to-do' },
  { name: 'In dev', category: 'in-progress' },
  { name: 'In review', category: 'in-progress' },
  { name: 'Complete', category: 'done' },
  { name: 'Rejected', category: 'canceled' },
];

function memoryStore(initial: UserConfig): UserConfigStore {
  let current = initial;
  return {
    read: () => Promise.resolve(current),
    write: (config) => {
      current = config;
      return Promise.resolve();
    },
  };
}

const issue = (number: number, extra: Partial<FakeIssueSeed> = {}): FakeIssueSeed => ({
  number,
  title: `Issue ${String(number)}`,
  body: BODY,
  labels: LABELS,
  createdAt: START,
  ...extra,
});

function setup(
  issues: readonly FakeIssueSeed[],
  /** Null: a fake GitHub forge, which reads no native status. */
  statuses: readonly FakeStatusSeed[] | null = FAKE_GITLAB_DEFAULT_STATUSES,
) {
  const repo: RepoRef = statuses === null ? { ...APP, forge: 'github', host: 'github.com' } : APP;
  const forge: FakeForge = createFakeForge(
    {
      forge: repo.forge,
      host: repo.host,
      repos: [
        {
          path: APP.path,
          files: { '.kanbai.yaml': RULES_YAML },
          issues,
          milestones: [{ title: 'Sprint 4', startDate: '2026-11-02' }],
          ...(statuses === null ? {} : { statuses }),
        },
      ],
    },
    { now: START },
  );
  forge.advance(HOUR);
  const config = memoryStore({ ...emptyUserConfig(), repos: [repo] });
  const forgeProvider = () => forge;
  const repositories = createRepositoryService({
    config,
    forgeProvider,
    provisionLabels: () => Promise.resolve({ created: [], caseConflicts: [] }),
  });
  const taskReads = createTaskReadService({ config, forgeProvider, repositories });
  const workflow = createTaskWorkflowService({ config, repositories, forgeProvider, taskReads });
  const sprints = createSprintService({
    config,
    repositories,
    forgeProvider,
    taskReads,
    now: () => forge.now(),
    timeZone: 'UTC',
  });
  const read = (number: number) => forge.getIssue(APP.path, number);
  const ref = (number: number): TaskRef => ({ repo, number });
  return { forge, workflow, taskReads, sprints, read, ref };
}

const task = (number: number): TaskRef => ({ repo: APP, number });

async function written<R extends { ok: boolean }>(promise: Promise<R>) {
  const result = await promise;
  if (!result.ok) throw new Error(`Refused: ${JSON.stringify(result)}`);
  return result as Extract<R, { ok: true }>;
}

describe('workflow with native statuses', () => {
  it('starts a task with the In progress status, without status:in-progress', async () => {
    const { workflow, read } = setup([issue(1)]);

    const { task: detail } = await written(workflow.start(task(1)));

    const after = await read(1);
    expect(after.status?.name).toBe('In progress');
    expect(after.labels).not.toContain('status:in-progress');
    expect(after.assignees.map((user) => user.login)).toEqual(['me']);
    expect(detail.status).toBe('in-progress');
  });

  it('maps a custom lifecycle by category, and keeps an In progress status already set', async () => {
    const { forge, workflow, read } = setup(
      [issue(1, { status: 'Ready' }), issue(2, { status: 'In review', assignees: ['me'] })],
      CUSTOM_STATUSES,
    );

    await written(workflow.start(task(1)));
    expect((await read(1)).status?.name).toBe('In dev');

    const update = vi.spyOn(forge, 'updateIssue');
    const { task: detail } = await written(workflow.start(task(2), { alreadyStarted: true }));
    expect(update).not.toHaveBeenCalled();
    expect((await read(2)).status?.name).toBe('In review');
    expect(detail.status).toBe('in-progress');

    await written(workflow.moveToTodo(task(2)));
    expect((await read(2)).status?.name).toBe('Ready');
  });

  it('refuses a task In progress by its status alone, and starts it again when asked', async () => {
    const { forge, workflow, read } = setup([issue(1, { status: 'To do' })]);
    await written(workflow.start(task(1)));
    expect((await read(1)).labels).not.toContain('status:in-progress');
    const update = vi.spyOn(forge, 'updateIssue');

    expect(await workflow.start(task(1))).toMatchObject({
      ok: false,
      code: 'already-in-progress',
      details: { task: task(1), assignees: [{ login: 'me' }] },
    });
    expect(update).not.toHaveBeenCalled();

    const again = await written(workflow.start(task(1), { alreadyStarted: true }));
    expect(again.task.status).toBe('in-progress');
  });

  it('startNext skips a task whose status became In progress after the list was read', async () => {
    const { forge, workflow, taskReads, read } = setup([
      issue(1, { milestone: 'Sprint 4' }),
      issue(2, { milestone: 'Sprint 4' }),
    ]);
    await taskReads.listAvailableForAgents();
    const statuses = await forge.listNativeStatuses?.(APP.path);
    const inProgress = statuses?.find((status) => status.category === 'in-progress');
    await forge.updateIssue(APP.path, 1, { status: inProgress?.id ?? '' });

    const { task: detail } = await written(workflow.startNext());

    expect(detail.number).toBe(2);
    expect((await read(2)).status?.name).toBe('In progress');
    expect((await read(1)).assignees).toEqual([]);
  });

  it('marks Done with a Done status, which closes the issue', async () => {
    const { workflow, read } = setup([issue(1, { status: 'In progress' })]);

    const { task: detail } = await written(workflow.markDone(task(1)));

    const after = await read(1);
    expect(after).toMatchObject({ state: 'closed', status: { name: 'Done' } });
    expect(detail.status).toBe('done');
  });

  it("abandons with a Canceled status after the abandoned label, and reads Won't do as Abandoned", async () => {
    const { forge, workflow, read } = setup([issue(1, { status: 'In progress' })]);
    const order: string[] = [];
    const addLabels = forge.addLabels.bind(forge);
    const updateIssue = forge.updateIssue.bind(forge);
    vi.spyOn(forge, 'addLabels').mockImplementation((...args) => {
      order.push('labels');
      return addLabels(...args);
    });
    vi.spyOn(forge, 'updateIssue').mockImplementation((...args) => {
      order.push('status');
      return updateIssue(...args);
    });

    const { task: detail } = await written(workflow.abandon(task(1), 'Duplicate of #2.'));

    expect(order).toEqual(['labels', 'status']);
    const after = await read(1);
    expect(after).toMatchObject({ state: 'closed', status: { name: "Won't do" } });
    expect(after.labels).toContain('abandoned');
    expect(detail.status).toBe('abandoned');
  });

  it('reads a task closed as canceled on the forge as Abandoned, without the label', async () => {
    const { taskReads } = setup([issue(1, { state: 'closed', status: 'Duplicate' })]);

    const read = await taskReads.getTask(task(1));

    expect(read).toMatchObject({ ok: true, task: { status: 'abandoned' } });
  });

  it('reopens a closed task In progress, and moves a task back to To do', async () => {
    const { workflow, read } = setup([
      issue(1, { state: 'closed' }),
      issue(2, { status: 'In progress' }),
    ]);

    const reopened = await written(workflow.reopen(task(1)));
    expect(await read(1)).toMatchObject({ state: 'open', status: { name: 'In progress' } });
    expect(reopened.task.status).toBe('in-progress');

    const back = await written(workflow.moveToTodo(task(2)));
    expect(await read(2)).toMatchObject({ state: 'open', status: { name: 'To do' } });
    expect(back.task.status).toBe('todo');
  });

  it('reopens an open task without changing its status, To do or In review', async () => {
    const { workflow, read } = setup(
      [issue(1, { status: 'Ready' }), issue(2, { status: 'In review' })],
      CUSTOM_STATUSES,
    );

    const todo = await written(workflow.reopen(task(1)));
    const review = await written(workflow.reopen(task(2)));

    expect(await read(1)).toMatchObject({ state: 'open', status: { name: 'Ready' } });
    expect(todo.task.status).toBe('todo');
    expect(await read(2)).toMatchObject({ state: 'open', status: { name: 'In review' } });
    expect(review.task.status).toBe('in-progress');
  });

  it('pauses and resumes a task In progress by its status alone, which stops its tracking', async () => {
    const { forge, workflow, taskReads, read } = setup([
      issue(1, {
        status: 'In progress',
        statusEvents: [{ status: 'In progress', actor: 'me', createdAt: START }],
      }),
    ]);

    const paused = await written(workflow.pause(task(1)));
    expect(paused.task.paused).toBe(true);
    expect((await read(1)).labels).toContain('paused');
    forge.advance(HOUR);
    const resumed = await written(workflow.resume(task(1)));
    expect(resumed.task.paused).toBe(false);
    expect((await read(1)).labels).not.toContain('paused');
    forge.advance(HOUR);

    const detail = await taskReads.getTask(task(1));
    if (!detail.ok) throw new Error(detail.message);
    // In progress from 09:00, paused at 10:00, resumed at 11:00.
    expect(detail.task.timeTracking.intervals).toEqual([
      { from: '2026-11-02T09:00:00.000Z', to: '2026-11-02T10:00:00.000Z' },
      { from: '2026-11-02T11:00:00.000Z', to: null },
    ]);
  });

  it('marks an abandoned task Done with the Done status of a custom lifecycle', async () => {
    const { workflow, read } = setup(
      [issue(1, { state: 'closed', status: 'Rejected', labels: [...LABELS, 'abandoned'] })],
      CUSTOM_STATUSES,
    );

    const { task: detail } = await written(workflow.markDone(task(1)));

    const after = await read(1);
    expect(after).toMatchObject({ state: 'closed', status: { name: 'Complete' } });
    expect(after.labels).not.toContain('abandoned');
    expect(detail.status).toBe('done');
  });

  it('moves to Triage without a To do status, and abandons without a Canceled one', async () => {
    const lifecycle: FakeStatusSeed[] = [
      { name: 'Inbox', category: 'triage' },
      { name: 'Doing', category: 'in-progress' },
      { name: 'Shipped', category: 'done' },
    ];
    const { workflow, read } = setup(
      [issue(1, { status: 'Doing' }), issue(2, { status: 'Doing' })],
      lifecycle,
    );

    await written(workflow.moveToTodo(task(1)));
    expect(await read(1)).toMatchObject({ state: 'open', status: { name: 'Inbox' } });

    const { task: detail } = await written(workflow.abandon(task(2), 'Out of scope.'));
    const after = await read(2);
    expect(after.state).toBe('closed');
    expect(after.labels).toContain('abandoned');
    expect(detail.status).toBe('abandoned');
  });

  it('keeps the label when the In progress status is refused, so that the task stays started', async () => {
    const { forge, workflow, read } = setup([
      issue(1, { state: 'closed', labels: [...LABELS, 'status:in-progress'] }),
    ]);
    vi.spyOn(forge, 'updateIssue').mockRejectedValueOnce(new Error('403 Forbidden'));

    await expect(workflow.reopen(task(1))).rejects.toThrow('403 Forbidden');

    expect((await read(1)).labels).toContain('status:in-progress');
  });

  it('keeps the reason and the label when the Canceled status is refused, then closes on retry', async () => {
    const { forge, workflow, read } = setup([issue(1, { status: 'In progress' })]);
    vi.spyOn(forge, 'updateIssue').mockRejectedValueOnce(new Error('502 Bad Gateway'));

    await expect(workflow.abandon(task(1), 'Out of scope.')).rejects.toThrow('502');

    const kept = await read(1);
    expect(kept.state).toBe('open');
    expect(kept.labels).toContain('abandoned');
    expect(
      (await forge.listComments(APP.path, 1)).some((comment) =>
        comment.body.includes('Out of scope.'),
      ),
    ).toBe(true);

    const { task: detail } = await written(workflow.abandon(task(1), 'Out of scope.'));
    expect(await read(1)).toMatchObject({ state: 'closed', status: { name: "Won't do" } });
    expect(detail.status).toBe('abandoned');
  });

  it('keeps the label on GitLab Free, where issues have no status', async () => {
    const { forge, workflow, read } = setup([issue(1)], []);
    const update = vi.spyOn(forge, 'updateIssue');

    await written(workflow.start(task(1)));

    const after = await read(1);
    expect(after.labels).toContain('status:in-progress');
    expect(after.status).toBeNull();
    expect(update.mock.calls.every(([, , change]) => change.status === undefined)).toBe(true);
  });

  it('keeps the label where the forge reads no native status (GitHub)', async () => {
    const { workflow, read, ref } = setup([issue(1)], null);

    await written(workflow.start(ref(1)));

    const after = await read(1);
    expect(after.labels).toContain('status:in-progress');
    expect(after).not.toHaveProperty('status');
  });
});

describe('moving status:in-progress to the native status', () => {
  it('sets the In progress status, then removes the label, when the backlog is read', async () => {
    const { taskReads, read } = setup([
      issue(1, { labels: [...LABELS, 'status:in-progress'] }),
      issue(2, { labels: [...LABELS, 'status:in-progress'], status: 'In progress' }),
      issue(3),
    ]);

    const backlog = await taskReads.listBacklog();

    expect(backlog.items.map((item) => [item.number, item.status])).toEqual([
      [1, 'in-progress'],
      [2, 'in-progress'],
      [3, 'todo'],
    ]);
    expect(await read(1)).toMatchObject({ status: { name: 'In progress' } });
    expect((await read(1)).labels).not.toContain('status:in-progress');
    expect((await read(2)).labels).not.toContain('status:in-progress');
    expect(await read(3)).toMatchObject({ status: { name: 'To do' } });
  });

  it('warns of a failed move on its own, and still syncs the ready label', async () => {
    const { forge, taskReads, read } = setup([
      issue(1, { labels: [...LABELS, 'status:in-progress'] }),
    ]);
    const refused = vi.spyOn(forge, 'updateIssue').mockRejectedValue(new Error('403 Forbidden'));

    const backlog = await taskReads.listBacklog();

    expect(backlog.items.map((item) => [item.number, item.status])).toEqual([[1, 'in-progress']]);
    expect(backlog.warnings).toEqual([
      expect.objectContaining({
        code: 'status-migration-failed',
        message: expect.stringContaining('403 Forbidden') as unknown,
      }),
    ]);
    expect((await read(1)).labels).toEqual([...LABELS, 'status:in-progress', 'ready']);

    // The next read moves it.
    refused.mockRestore();
    taskReads.refreshAll();
    const again = await taskReads.listBacklog();
    expect(again.warnings).toEqual([]);
    expect(await read(1)).toMatchObject({ status: { name: 'In progress' } });
    expect((await read(1)).labels).not.toContain('status:in-progress');
  });

  it('warns when the label cannot be removed after the status, and removes it on the next read', async () => {
    const { forge, taskReads, read } = setup([
      issue(1, { labels: [...LABELS, 'status:in-progress'] }),
    ]);
    const refused = vi
      .spyOn(forge, 'removeLabels')
      .mockRejectedValueOnce(new Error('500 Internal Server Error'));

    const backlog = await taskReads.listBacklog();

    expect(backlog.warnings.map((warning) => warning.code)).toEqual(['status-migration-failed']);
    expect(await read(1)).toMatchObject({ status: { name: 'In progress' } });
    expect((await read(1)).labels).toContain('status:in-progress');

    refused.mockRestore();
    taskReads.refreshAll();
    const update = vi.spyOn(forge, 'updateIssue');
    await taskReads.listBacklog();
    // The status is already In progress: only the label goes.
    expect(update).not.toHaveBeenCalled();
    expect((await read(1)).labels).not.toContain('status:in-progress');
  });

  it('leaves the label alone on GitLab Free, without asking for the statuses', async () => {
    const { forge, taskReads, read } = setup(
      [issue(1, { labels: [...LABELS, 'status:in-progress'] })],
      [],
    );
    const catalog = vi.spyOn(forge, 'listNativeStatuses');

    await taskReads.listBacklog();

    expect(catalog).not.toHaveBeenCalled();

    expect((await read(1)).labels).toContain('status:in-progress');
  });
});

describe('time tracking with native statuses', () => {
  it('counts the periods of an In progress status, across the move from the label', async () => {
    // Started with the label at 09:00, moved to the status at 10:00, set to In review at 11:00,
    // back to To do at 12:00: 3 hours in progress, the custom In review status included.
    const { taskReads } = setup(
      [
        issue(1, {
          status: 'Ready',
          labelEvents: [
            { label: 'type:bugfix', action: 'added', actor: 'me', createdAt: START },
            {
              label: 'status:in-progress',
              action: 'added',
              actor: 'me',
              createdAt: '2026-11-02T09:00:00.000Z',
            },
            {
              label: 'status:in-progress',
              action: 'removed',
              actor: 'me',
              createdAt: '2026-11-02T10:00:00.000Z',
            },
          ],
          statusEvents: [
            { status: 'In dev', actor: 'me', createdAt: '2026-11-02T10:00:00.000Z' },
            { status: 'In review', actor: 'me', createdAt: '2026-11-02T11:00:00.000Z' },
            { status: 'Ready', actor: 'me', createdAt: '2026-11-02T12:00:00.000Z' },
          ],
        }),
      ],
      CUSTOM_STATUSES,
    );

    const read = await taskReads.getTask(task(1));

    if (!read.ok) throw new Error(read.message);
    expect(read.task.timeTracking).toEqual({
      running: false,
      intervals: [{ from: '2026-11-02T09:00:00.000Z', to: '2026-11-02T12:00:00.000Z' }],
    });
  });

  it('reads the status events itself when the task bundle leaves them out', async () => {
    const { forge, taskReads } = setup(
      [
        issue(1, {
          status: 'Ready',
          statusEvents: [
            { status: 'In dev', actor: 'me', createdAt: '2026-11-02T09:00:00.000Z' },
            { status: 'Ready', actor: 'me', createdAt: '2026-11-02T11:00:00.000Z' },
          ],
        }),
      ],
      CUSTOM_STATUSES,
    );
    // A bundle as GitLab gives it when the issue has more notes than one page: no status events.
    const bundled = Object.assign(forge, {
      async readTaskBundle(path: string, number: number) {
        return {
          repository: await forge.getRepository(path),
          file: await forge.readFile(path, '.kanbai.yaml'),
          issue: await forge.getIssue(path, number),
          comments: await forge.listComments(path, number),
          labelEvents: await forge.listLabelEvents(path, number),
          stateEvents: await forge.listStateEvents(path, number),
          milestones: await forge.listMilestones(path),
          linkedChangeRequests: [],
        };
      },
    });
    const statusEvents = vi.spyOn(bundled, 'listStatusEvents');

    const read = await taskReads.getTask(task(1));

    if (!read.ok) throw new Error(read.message);
    expect(statusEvents).toHaveBeenCalledWith(APP.path, 1);
    expect(read.task.timeTracking.intervals).toEqual([
      { from: '2026-11-02T09:00:00.000Z', to: '2026-11-02T11:00:00.000Z' },
    ]);
  });

  it('gives the sprint time report the hours of the status events', async () => {
    const { forge, sprints } = setup(
      [
        issue(1, {
          milestone: 'Sprint 4',
          assignees: ['me'],
          status: 'In progress',
          comments: [
            {
              author: 'me',
              createdAt: START,
              body: formatStartComment({
                sprint: 4,
                statusAtStart: 'todo',
                estimatedSp: null,
                plannedSp: null,
              }),
            },
          ],
          statusEvents: [
            { status: 'To do', actor: 'me', createdAt: START },
            { status: 'In progress', actor: 'me', createdAt: '2026-11-02T13:00:00.000Z' },
          ],
        }),
      ],
      FAKE_GITLAB_DEFAULT_STATUSES,
    );

    // From 10:00 on Monday 2 November to 12:00 on Tuesday: In progress from 13:00 to 17:00 on
    // Monday, then from 09:00 to 12:00.
    forge.advance(26 * HOUR);
    const report = await sprints.timeReport(4);

    if (!report.ok) throw new Error(report.message);
    expect(report.tasks).toEqual([
      { ref: task(1), title: 'Issue 1', type: 'bugfix', assignee: 'me', trackedHours: 7 },
    ]);
  });

  it('prepares the closing of a sprint with the hours of the status events', async () => {
    const { forge, sprints } = setup([
      issue(1, {
        milestone: 'Sprint 4',
        assignees: ['me'],
        status: 'In progress',
        comments: [
          {
            author: 'me',
            createdAt: START,
            body: formatStartComment({
              sprint: 4,
              statusAtStart: 'todo',
              estimatedSp: null,
              plannedSp: null,
            }),
          },
        ],
        statusEvents: [
          { status: 'To do', actor: 'me', createdAt: START },
          { status: 'In progress', actor: 'me', createdAt: '2026-11-02T13:00:00.000Z' },
        ],
      }),
    ]);

    // In progress from 13:00 to 17:00 on Monday, then from 09:00 to 12:00 on Tuesday.
    forge.advance(26 * HOUR);
    const prepared = await sprints.prepareClosing();

    if (!prepared.ok) throw new Error(prepared.message);
    expect(
      prepared.time.tasks.map((task) => [task.ref.number, task.assignee, task.trackedHours]),
    ).toEqual([[1, 'me', 7]]);
  });

  it('warns when the status events of a sprint task cannot be read, and counts them once they can', async () => {
    const { forge, sprints } = setup([
      issue(1, {
        milestone: 'Sprint 4',
        assignees: ['me'],
        status: 'In progress',
        comments: [
          {
            author: 'me',
            createdAt: START,
            body: formatStartComment({
              sprint: 4,
              statusAtStart: 'todo',
              estimatedSp: null,
              plannedSp: null,
            }),
          },
        ],
        statusEvents: [{ status: 'In progress', actor: 'me', createdAt: START }],
      }),
    ]);
    forge.advance(2 * HOUR);
    const failing = vi
      .spyOn(forge, 'listStatusEvents')
      .mockRejectedValueOnce(new Error('GitLab is down'));

    const failed = await sprints.timeReport(4);

    if (!failed.ok) throw new Error(failed.message);
    expect(failed.tasks).toEqual([]);
    expect(failed.repoWarnings).toHaveLength(1);
    expect(failed.repoWarnings[0]).toMatchObject({ repo: APP, code: 'unreachable' });
    expect(failed.repoWarnings[0]?.message).toContain('GitLab is down');
    failing.mockRestore();

    const report = await sprints.timeReport(4);

    if (!report.ok) throw new Error(report.message);
    expect(report.repoWarnings).toEqual([]);
    expect(report.tasks).toEqual([
      { ref: task(1), title: 'Issue 1', type: 'bugfix', assignee: 'me', trackedHours: 3 },
    ]);
  });
});

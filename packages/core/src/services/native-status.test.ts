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
  /** Null: the fake reads no native status, as on GitHub. */
  statuses: readonly FakeStatusSeed[] | null = FAKE_GITLAB_DEFAULT_STATUSES,
) {
  const forge: FakeForge = createFakeForge(
    {
      forge: 'gitlab',
      host: 'gitlab.com',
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
  const config = memoryStore({ ...emptyUserConfig(), repos: [APP] });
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
  return { forge, workflow, taskReads, sprints, read };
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
    const { task: detail } = await written(workflow.start(task(2)));
    expect(update).not.toHaveBeenCalled();
    expect((await read(2)).status?.name).toBe('In review');
    expect(detail.status).toBe('in-progress');

    await written(workflow.moveToTodo(task(2)));
    expect((await read(2)).status?.name).toBe('Ready');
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
    const { workflow, read } = setup([issue(1)], null);

    await written(workflow.start(task(1)));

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

  it('leaves the label alone on GitLab Free', async () => {
    const { taskReads, read } = setup(
      [issue(1, { labels: [...LABELS, 'status:in-progress'] })],
      [],
    );

    await taskReads.listBacklog();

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
});

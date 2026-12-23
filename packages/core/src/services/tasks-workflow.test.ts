import { describe, expect, it, vi } from 'vitest';
import { emptyUserConfig, type UserConfig, type UserConfigStore } from '../config/user-config.js';
import { formatIssueBody } from '../domain/issue-body.js';
import {
  formatAbandonedComment,
  formatBlockedComment,
  formatUnblockedComment,
} from '../domain/sprint-records.js';
import type { RepoRef, TaskRef } from '../domain/types.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import type { FakeForgeSeed, FakeIssueSeed } from '../forge/fake-forge-seed.js';
import { ForgeAuthError, ForgeError, ForgeNotFoundError } from '../forge/errors.js';
import { createRepositoryService } from './repositories.js';
import { createTaskReadService } from './tasks-read.js';
import {
  StartIncompleteError,
  createTaskWorkflowService,
  type TaskWorkflowService,
} from './tasks-workflow.js';

const RULES_YAML = `version: 1
types:
  documentation: { storyPoints: optional }
`;

const API: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/api' };
const OTHER: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/other' };

const START = '2026-11-02T12:00:00.000Z';
const HOUR = 3_600_000;
const BODY = formatIssueBody({ description: '', definitionOfDone: ['Done'] });
const LABELS = ['type:documentation', 'priority:normal'];

const TODO = 1;
const IN_PROGRESS = 2;
const DONE = 3;
const ABANDONED = 4;
const BOBS = 5;
const MINE = 6;
const BLOCKED = 7;
const SHARED = 8;
const MINE_UPPERCASE = 9;

const seed: FakeForgeSeed = {
  repos: [
    {
      path: 'acme/api',
      files: { '.kanbai.yaml': RULES_YAML },
      issues: [
        { number: TODO, title: 'To do', body: BODY, labels: LABELS, createdAt: START },
        {
          number: IN_PROGRESS,
          title: 'In progress',
          body: BODY,
          labels: [...LABELS, 'status:in-progress'],
          assignees: ['me'],
          createdAt: START,
        },
        {
          number: DONE,
          title: 'Done',
          body: BODY,
          state: 'closed',
          labels: [...LABELS, 'status:in-progress'],
          createdAt: START,
        },
        {
          number: ABANDONED,
          title: 'Abandoned',
          body: BODY,
          state: 'closed',
          labels: [...LABELS, 'abandoned'],
          createdAt: START,
        },
        {
          number: BOBS,
          title: 'Bob works on it',
          body: BODY,
          labels: LABELS,
          assignees: ['bob'],
          createdAt: START,
        },
        {
          number: MINE,
          title: 'Mine',
          body: BODY,
          labels: LABELS,
          assignees: ['me'],
          createdAt: START,
        },
        {
          number: BLOCKED,
          title: 'Blocked',
          body: BODY,
          labels: [...LABELS, 'blocked'],
          createdAt: START,
        },
        {
          number: SHARED,
          title: 'Shared',
          body: BODY,
          labels: LABELS,
          assignees: ['me', 'bob'],
          createdAt: START,
        },
        {
          number: MINE_UPPERCASE,
          title: 'Mine, login spelled in capitals',
          body: BODY,
          labels: LABELS,
          assignees: ['ME'],
          createdAt: START,
        },
      ],
    },
  ],
  users: [
    { login: 'alice', name: 'Alice', avatarUrl: 'https://github.com/avatars/alice' },
    { login: 'bob', name: 'Bob', avatarUrl: 'https://github.com/avatars/bob' },
  ],
};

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

function setup(forgeSeed: FakeForgeSeed = seed, repos: RepoRef[] = [API]) {
  const forge: FakeForge = createFakeForge(forgeSeed, { now: START });
  forge.advance(HOUR);
  const config = memoryStore({ ...emptyUserConfig(), repos });
  const forgeProvider = () => forge;
  const repositories = createRepositoryService({
    config,
    forgeProvider,
    provisionLabels: () => Promise.resolve({ created: [], caseConflicts: [] }),
  });
  const taskReads = createTaskReadService({ config, forgeProvider, repositories });
  const invalidate = vi.spyOn(taskReads, 'invalidate');
  const service = createTaskWorkflowService({ config, repositories, forgeProvider, taskReads });
  const issue = (number: number) => forge.getIssue('acme/api', number);
  const labels = async (number: number) => [...(await issue(number)).labels].sort();
  const assignees = async (number: number) =>
    (await issue(number)).assignees.map((user) => user.login);
  const comments = async (number: number) =>
    (await forge.listComments('acme/api', number)).map((comment) => comment.body);
  return {
    forge,
    repositories,
    service,
    taskReads,
    invalidate,
    issue,
    labels,
    assignees,
    comments,
  };
}

const task = (number: number): TaskRef => ({ repo: API, number });

async function written<R extends { ok: boolean }>(promise: Promise<R>) {
  const result = await promise;
  if (!result.ok) throw new Error(`Refused: ${JSON.stringify(result)}`);
  return result as Extract<R, { ok: true }>;
}

describe('start', () => {
  it('adds status:in-progress and assigns the current user when nobody is assigned', async () => {
    const { service, labels, assignees, invalidate } = setup();
    const { task: detail } = await written(service.start(task(TODO)));
    expect(await labels(TODO)).toContain('status:in-progress');
    expect(await assignees(TODO)).toEqual(['me']);
    expect(detail).toMatchObject({ status: 'in-progress', assignee: { login: 'me' } });
    expect(invalidate).toHaveBeenCalledWith(API);
  });

  it('reopens a closed issue, and drops abandoned so that it is in progress', async () => {
    const { service, issue, labels } = setup();
    const done = await written(service.start(task(DONE)));
    expect(done.task.status).toBe('in-progress');
    expect((await issue(DONE)).state).toBe('open');

    const abandoned = await written(service.start(task(ABANDONED)));
    expect(abandoned.task.status).toBe('in-progress');
    expect(await labels(ABANDONED)).not.toContain('abandoned');
  });

  it('writes no assignee when the current user is already assigned', async () => {
    const { forge, service, labels } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    await written(service.start(task(MINE)));
    expect(update).not.toHaveBeenCalled();
    expect(await labels(MINE)).toContain('status:in-progress');
  });

  it('refuses a task assigned to someone else, then takes it over when asked', async () => {
    const { service, labels, assignees } = setup();
    const refused = await service.start(task(BOBS));
    expect(refused).toMatchObject({
      ok: false,
      code: 'assigned-to-someone-else',
      details: { task: task(BOBS), assignees: [{ login: 'bob' }], currentUser: 'me' },
    });
    expect(await labels(BOBS)).toEqual(LABELS.slice().sort());
    expect(await assignees(BOBS)).toEqual(['bob']);

    const { task: detail } = await written(service.start(task(BOBS), { takeOver: true }));
    expect(await assignees(BOBS)).toEqual(['me']);
    expect(detail).toMatchObject({ status: 'in-progress', assignee: { login: 'me' } });
  });

  it('starts a task assigned to someone else without changing its assignee when asked', async () => {
    const { forge, service, labels, assignees } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    const { task: detail } = await written(service.start(task(BOBS), { keepAssignee: true }));
    expect(detail).toMatchObject({ status: 'in-progress', assignee: { login: 'bob' } });
    expect(await assignees(BOBS)).toEqual(['bob']);
    expect(await labels(BOBS)).toContain('status:in-progress');
    expect(update).not.toHaveBeenCalled();

    await written(service.start(task(SHARED), { keepAssignee: true }));
    expect(await assignees(SHARED)).toEqual(['me', 'bob']);
  });

  it('still assigns the current user when keepAssignee finds nobody assigned', async () => {
    const { service, assignees } = setup();
    await written(service.start(task(TODO), { keepAssignee: true }));
    expect(await assignees(TODO)).toEqual(['me']);
  });

  it('refuses takeOver and keepAssignee together without touching the task', async () => {
    const { forge, service, labels, assignees } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    expect(await service.start(task(BOBS), { takeOver: true, keepAssignee: true })).toMatchObject({
      ok: false,
      code: 'conflicting-start-options',
    });
    expect(await assignees(BOBS)).toEqual(['bob']);
    expect(await labels(BOBS)).not.toContain('status:in-progress');
    expect(update).not.toHaveBeenCalled();
  });

  it('counts the other assignees when the current user shares the task', async () => {
    const { service, assignees } = setup();
    expect(await service.start(task(SHARED))).toMatchObject({
      ok: false,
      code: 'assigned-to-someone-else',
      details: { assignees: [{ login: 'bob' }], currentUser: 'me' },
    });
    expect(await assignees(SHARED)).toEqual(['me', 'bob']);

    await written(service.start(task(SHARED), { takeOver: true }));
    expect(await assignees(SHARED)).toEqual(['me']);
  });

  it('leaves reads on what the forge has when the assignment fails after the labels', async () => {
    const { forge, service, taskReads, labels } = setup();
    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { status: 'todo' } });
    vi.spyOn(forge, 'updateIssue').mockRejectedValueOnce(new Error('The forge is down.'));

    await expect(service.start(task(TODO))).rejects.toThrow('The forge is down.');

    expect(await labels(TODO)).toContain('status:in-progress');
    expect(await taskReads.getTask(task(TODO))).toMatchObject({
      task: { status: 'in-progress', assignee: null },
    });
  });

  it('compares logins case-insensitively', async () => {
    const { forge, service, labels } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    const { task: detail } = await written(service.start(task(MINE_UPPERCASE)));
    expect(detail.status).toBe('in-progress');
    expect(await labels(MINE_UPPERCASE)).toContain('status:in-progress');
    expect(update).not.toHaveBeenCalled();
  });
});

describe('start on a task already In progress', () => {
  it('refuses the second of two starts with the same login, and writes nothing', async () => {
    const { forge, service, taskReads } = setup();
    await written(service.start(task(TODO)));
    const update = vi.spyOn(forge, 'updateIssue');
    const addLabels = vi.spyOn(forge, 'addLabels');

    const refused = await service.start(task(TODO));

    expect(refused).toMatchObject({
      ok: false,
      code: 'already-in-progress',
      message: expect.stringContaining('assigned to you (me)') as string,
      details: { task: task(TODO), assignees: [{ login: 'me' }] },
    });
    expect(update).not.toHaveBeenCalled();
    expect(addLabels).not.toHaveBeenCalled();
    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { status: 'in-progress' } });
  });

  it('decides on the issue as the forge has it, and drops the cached reads it contradicts', async () => {
    const { forge, service, taskReads } = setup();
    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { status: 'todo' } });
    await forge.addLabels('acme/api', TODO, ['status:in-progress']);

    expect(await service.start(task(TODO))).toMatchObject({
      code: 'already-in-progress',
      message: expect.stringContaining('assigned to nobody') as string,
      details: { assignees: [] },
    });
    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { status: 'in-progress' } });
  });

  it('goes on with it with alreadyStarted', async () => {
    const { service } = setup();
    const { task: detail } = await written(
      service.start(task(IN_PROGRESS), { alreadyStarted: true }),
    );
    expect(detail).toMatchObject({ status: 'in-progress', assignee: { login: 'me' } });
  });

  it('refuses it when paused, takeOver or keepAssignee given: nobody else has it', async () => {
    const { service, labels } = setup();
    await written(service.pause(task(IN_PROGRESS)));
    for (const options of [{}, { takeOver: true }, { keepAssignee: true }]) {
      expect(await service.start(task(IN_PROGRESS), options)).toMatchObject({
        code: 'already-in-progress',
      });
    }
    expect(await labels(IN_PROGRESS)).toContain('paused');
  });

  it('goes on with it with keepAssignee and alreadyStarted, keeping the assignees', async () => {
    const { forge, service, assignees } = setup();
    await forge.addLabels('acme/api', BOBS, ['status:in-progress']);
    for (const number of [IN_PROGRESS, BOBS]) {
      const before = await assignees(number);
      const { task: detail } = await written(
        service.start(task(number), { keepAssignee: true, alreadyStarted: true }),
      );
      expect(detail.status).toBe('in-progress');
      expect(await assignees(number)).toEqual(before);
    }
  });

  it("refuses someone else's with assigned-to-someone-else, unless takeOver or keepAssignee", async () => {
    const { forge, service, assignees } = setup();
    await forge.addLabels('acme/api', BOBS, ['status:in-progress']);
    for (const options of [{}, { alreadyStarted: true }]) {
      expect(await service.start(task(BOBS), options)).toMatchObject({
        code: 'assigned-to-someone-else',
      });
    }
    await written(service.start(task(BOBS), { keepAssignee: true }));
    expect(await assignees(BOBS)).toEqual(['bob']);
    await written(service.start(task(BOBS), { takeOver: true }));
    expect(await assignees(BOBS)).toEqual(['me']);
  });
});

describe('startNext', () => {
  const sprintIssue = (number: number, extra: Partial<FakeIssueSeed> = {}): FakeIssueSeed => ({
    number,
    title: `Issue ${String(number)}`,
    body: BODY,
    labels: LABELS,
    milestone: 'Sprint 4',
    createdAt: START,
    ...extra,
  });
  const sprintSeed = (
    issues: readonly FakeIssueSeed[],
    milestones = [{ title: 'Sprint 4' }],
  ): FakeForgeSeed => ({
    ...seed,
    repos: [
      { path: 'acme/api', files: { '.kanbai.yaml': RULES_YAML }, milestones, issues },
      { path: 'acme/other' },
    ],
  });
  const OPEN = [
    sprintIssue(1),
    sprintIssue(2, { labels: ['type:documentation', 'priority:high'] }),
    sprintIssue(3),
  ];

  it('starts the tasks in the order of the list, one per call, until none is left', async () => {
    const { service, taskReads } = setup(
      sprintSeed([...OPEN, sprintIssue(4, { labels: [...LABELS, 'blocked'] })]),
    );
    const listed = (await taskReads.listAvailableForAgents()).items.map((item) => item.number);
    expect(listed).toEqual([2, 1, 3]);

    const started: number[] = [];
    while (started.length < listed.length) {
      const { task: detail } = await written(service.startNext());
      expect(detail).toMatchObject({ status: 'in-progress', assignee: { login: 'me' } });
      started.push(detail.number);
    }
    expect(started).toEqual(listed);
    expect(await service.startNext()).toMatchObject({
      ok: false,
      code: 'no-available-task',
      details: { sprint: 4, team: null, warnings: [] },
    });
  });

  it.each<[string, (forge: FakeForge) => Promise<unknown>]>([
    ['started', (forge) => forge.addLabels('acme/api', 2, ['status:in-progress'])],
    ['assigned to me', (forge) => forge.updateIssue('acme/api', 2, { assignee: 'me' })],
    ['assigned to someone else', (forge) => forge.updateIssue('acme/api', 2, { assignee: 'bob' })],
    ['blocked', (forge) => forge.addLabels('acme/api', 2, ['blocked'])],
    ['closed', (forge) => forge.updateIssue('acme/api', 2, { state: 'closed' })],
    ['taken out of the sprint', (forge) => forge.updateIssue('acme/api', 2, { milestone: null })],
  ])('goes on with the next task when the first was %s since the list', async (_, change) => {
    const { forge, service, taskReads, issue } = setup(sprintSeed(OPEN));
    await taskReads.listAvailableForAgents();
    await change(forge);
    const changed = await issue(2);

    const { task: detail } = await written(service.startNext());

    expect(detail.number).toBe(1);
    expect(await issue(2)).toEqual(changed);
  });

  it('goes on with the next task when the first was deleted since the list', async () => {
    const { forge, service, taskReads } = setup(sprintSeed(OPEN));
    await taskReads.listAvailableForAgents();
    vi.spyOn(forge, 'getIssue').mockRejectedValueOnce(
      new ForgeNotFoundError('gone', { forge: 'github', host: 'github.com', status: 404 }),
    );

    expect((await written(service.startNext())).task.number).toBe(1);
  });

  it('throws the forge error, not no-active-sprint, when the sprint could not be read', async () => {
    const { forge, service } = setup(sprintSeed(OPEN));
    const expired = new ForgeAuthError('Log in again.', {
      forge: 'github',
      host: 'github.com',
      status: 401,
    });
    vi.spyOn(forge, 'listMilestones').mockRejectedValue(expired);
    await expect(service.startNext()).rejects.toBe(expired);
  });

  it.each<[string, (forge: FakeForge, error: Error) => void]>([
    [
      'every read of the forge',
      (forge, error) => {
        for (const method of [
          'listOpenIssues',
          'readFile',
          'listMilestones',
          'getIssue',
        ] as const) {
          vi.spyOn(forge, method).mockRejectedValue(error);
        }
      },
    ],
    [
      'the backlog of the repository holding the sprint',
      (forge, error) => {
        const listOpenIssues = forge.listOpenIssues.bind(forge);
        vi.spyOn(forge, 'listOpenIssues').mockImplementation((path) =>
          path === 'acme/api' ? Promise.reject(error) : listOpenIssues(path),
        );
      },
    ],
  ])('throws the forge error, not no-active-sprint, when %s fails', async (_, fail) => {
    const { forge, service } = setup(sprintSeed(OPEN), [API, OTHER]);
    const expired = new ForgeAuthError('Log in again.', {
      forge: 'github',
      host: 'github.com',
      status: 401,
    });
    fail(forge, expired);
    await expect(service.startNext()).rejects.toBe(expired);
  });

  it('still throws a forge error when the repository answers again meanwhile', async () => {
    const { forge, service, labels } = setup(sprintSeed(OPEN));
    vi.spyOn(forge, 'listMilestones').mockRejectedValueOnce(
      new ForgeError('github.com answered 502.', {
        forge: 'github',
        host: 'github.com',
        status: 502,
      }),
    );
    const error = await service.startNext().catch((caught: unknown) => caught);
    expect(error).toBeInstanceOf(ForgeError);
    expect((error as Error).message).toContain('github.com answered 502.');
    expect(await labels(2)).not.toContain('status:in-progress');
  });

  it('stops on a refusal of the repository when reading a task, without starting another one', async () => {
    const { forge, repositories, service, taskReads, labels } = setup(sprintSeed(OPEN));
    // The list as it was read, before the rules of acme/api broke.
    const listed = await taskReads.listAvailableForAgents();
    vi.spyOn(taskReads, 'listAvailableForAgents').mockResolvedValue(listed);
    repositories.refresh();
    vi.spyOn(forge, 'readFile').mockResolvedValue('version: [');

    expect(await service.startNext()).toMatchObject({ ok: false, code: 'invalid-rules' });
    for (const number of [1, 2, 3]) {
      expect(await labels(number)).not.toContain('status:in-progress');
    }
  });

  it('stops on a forge error when reading a task, without starting another one', async () => {
    const { forge, service, taskReads, labels } = setup(sprintSeed(OPEN));
    await taskReads.listAvailableForAgents();
    const down = new ForgeError('down', { forge: 'github', host: 'github.com', status: 502 });
    vi.spyOn(forge, 'getIssue').mockRejectedValueOnce(down);

    await expect(service.startNext()).rejects.toBe(down);
    for (const number of [1, 2, 3]) {
      expect(await labels(number)).not.toContain('status:in-progress');
    }
  });

  it('names the task when the forge fails half way, without starting another one', async () => {
    const { forge, service, labels } = setup(sprintSeed(OPEN));
    vi.spyOn(forge, 'updateIssue').mockRejectedValueOnce(
      new ForgeError('github.com answered 502.', {
        forge: 'github',
        host: 'github.com',
        status: 502,
      }),
    );

    const error = await service.startNext().catch((caught: unknown) => caught);

    expect(error).toBeInstanceOf(StartIncompleteError);
    expect(error).toMatchObject({ task: task(2), status: 502 });
    expect(await labels(2)).toContain('status:in-progress');
    expect(await labels(1)).not.toContain('status:in-progress');
  });

  it('refuses without an active sprint, and keeps the repository warnings either way', async () => {
    const warnings = [{ repo: OTHER, code: 'missing-rules' }];
    const none = setup(sprintSeed([], []), [API, OTHER]);
    expect(await none.service.startNext()).toMatchObject({
      ok: false,
      code: 'no-active-sprint',
      details: { team: null, warnings },
    });

    const one = setup(sprintSeed([sprintIssue(1)]), [API, OTHER]);
    expect(await written(one.service.startNext())).toMatchObject({ warnings });
    expect(await one.service.startNext()).toMatchObject({
      code: 'no-available-task',
      details: { warnings },
    });
  });

  it('starts a task of the repositories that answer, then names the one that does not', async () => {
    const base = sprintSeed([sprintIssue(1)]);
    const { forge, service } = setup(
      {
        ...base,
        repos: [
          ...(base.repos ?? []).filter((repo) => repo.path !== 'acme/other'),
          {
            path: 'acme/other',
            files: { '.kanbai.yaml': RULES_YAML },
            milestones: [{ title: 'Sprint 4' }],
            issues: [sprintIssue(7)],
          },
        ],
      },
      [API, OTHER],
    );
    const listOpenIssues = forge.listOpenIssues.bind(forge);
    vi.spyOn(forge, 'listOpenIssues').mockImplementation((path, ...rest) =>
      path === 'acme/other'
        ? Promise.reject(
            new ForgeError('github.com answered 502.', {
              forge: 'github',
              host: 'github.com',
              status: 502,
            }),
          )
        : listOpenIssues(path, ...rest),
    );
    const warnings = [{ repo: OTHER, code: 'unreachable' }];

    expect(await written(service.startNext())).toMatchObject({ task: { number: 1 }, warnings });
    expect(await service.startNext()).toMatchObject({
      code: 'no-available-task',
      message: expect.stringMatching(/could not be read and may have one: .*acme\/other/) as string,
      details: { warnings },
    });
  });
});

describe('status changes', () => {
  it('moveToTodo removes status:in-progress and keeps the assignee', async () => {
    const { service, labels, assignees } = setup();
    const { task: detail } = await written(service.moveToTodo(task(IN_PROGRESS)));
    expect(detail.status).toBe('todo');
    expect(await labels(IN_PROGRESS)).not.toContain('status:in-progress');
    expect(await assignees(IN_PROGRESS)).toEqual(['me']);
  });

  it('moveToTodo reopens a closed issue', async () => {
    const { service, issue, labels } = setup();
    const { task: detail } = await written(service.moveToTodo(task(DONE)));
    expect(detail.status).toBe('todo');
    expect((await issue(DONE)).state).toBe('open');
    expect(await labels(DONE)).toEqual(LABELS.slice().sort().concat('ready').sort());
  });

  it('markDone closes the issue and removes status:in-progress', async () => {
    const { service, issue, labels } = setup();
    const { task: detail } = await written(service.markDone(task(IN_PROGRESS)));
    expect(detail).toMatchObject({ status: 'done', ready: false });
    expect((await issue(IN_PROGRESS)).state).toBe('closed');
    expect(await labels(IN_PROGRESS)).toEqual(LABELS.slice().sort());
  });

  it('markDone turns an abandoned task into a done one, closed again as completed', async () => {
    const { forge, service, labels } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    const { task: detail } = await written(service.markDone(task(ABANDONED)));
    expect(detail.status).toBe('done');
    expect(await labels(ABANDONED)).not.toContain('abandoned');
    expect(update).toHaveBeenCalledWith('acme/api', ABANDONED, {
      state: 'closed',
      closeAsNotPlanned: false,
    });
  });

  it('markDone sends no close reason for a task that was not abandoned', async () => {
    const { forge, service } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    await written(service.markDone(task(IN_PROGRESS)));
    expect(update).toHaveBeenCalledWith('acme/api', IN_PROGRESS, { state: 'closed' });
    await written(service.markDone(task(DONE)));
    expect(update).toHaveBeenCalledTimes(1);
  });

  it('reopen reopens the issue, keeping its labels but abandoned', async () => {
    const { service, issue, labels } = setup();
    const done = await written(service.reopen(task(DONE)));
    expect(done.task.status).toBe('in-progress');
    expect((await issue(DONE)).state).toBe('open');

    const abandoned = await written(service.reopen(task(ABANDONED)));
    expect(abandoned.task.status).toBe('todo');
    expect(await labels(ABANDONED)).not.toContain('abandoned');
  });

  it('writes nothing when the issue already is in the wanted state', async () => {
    const { forge, service } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    const remove = vi.spyOn(forge, 'removeLabels');
    await written(service.moveToTodo(task(TODO)));
    await written(service.reopen(task(TODO)));
    expect(update).not.toHaveBeenCalled();
    expect(remove).not.toHaveBeenCalled();
  });
});

describe('pause and resume', () => {
  it('pauses an in-progress task, which stops its time tracking, and resumes it', async () => {
    const { forge, service, labels } = setup();
    const paused = await written(service.pause(task(IN_PROGRESS)));
    expect(await labels(IN_PROGRESS)).toContain('paused');
    expect(paused.task).toMatchObject({ status: 'in-progress', paused: true });
    expect(paused.task.timeTracking.running).toBe(false);
    // Tracked from the seed (START) to the pause, one hour later.
    expect(paused.task.timeTracking.intervals).toEqual([{ from: START, to: forge.now() }]);

    forge.advance(2 * HOUR);
    const resumed = await written(service.resume(task(IN_PROGRESS)));
    expect(await labels(IN_PROGRESS)).not.toContain('paused');
    expect(resumed.task).toMatchObject({ paused: false });
    expect(resumed.task.timeTracking).toEqual({
      running: true,
      intervals: [
        { from: START, to: new Date(Date.parse(START) + HOUR).toISOString() },
        { from: forge.now(), to: null },
      ],
    });
  });

  it('refuses to pause a task that is not in progress or already paused', async () => {
    const { service } = setup();
    expect(await service.pause(task(TODO))).toMatchObject({
      ok: false,
      code: 'not-in-progress',
      details: { task: task(TODO) },
    });
    expect(await service.pause(task(DONE))).toMatchObject({ ok: false, code: 'not-in-progress' });
    await written(service.pause(task(IN_PROGRESS)));
    expect(await service.pause(task(IN_PROGRESS))).toMatchObject({
      ok: false,
      code: 'already-paused',
    });
  });

  it('refuses to resume a task that is not paused', async () => {
    const { service } = setup();
    expect(await service.resume(task(IN_PROGRESS))).toMatchObject({
      ok: false,
      code: 'not-paused',
      details: { task: task(IN_PROGRESS) },
    });
  });

  it.each([
    [
      'start',
      (service: TaskWorkflowService, ref: TaskRef) => service.start(ref, { alreadyStarted: true }),
    ],
    ['moveToTodo', (service: TaskWorkflowService, ref: TaskRef) => service.moveToTodo(ref)],
    ['markDone', (service: TaskWorkflowService, ref: TaskRef) => service.markDone(ref)],
    ['abandon', (service: TaskWorkflowService, ref: TaskRef) => service.abandon(ref, 'Reason')],
  ])('%s removes paused', async (_, act) => {
    const { service, labels } = setup();
    await written(service.pause(task(IN_PROGRESS)));
    await act(service, task(IN_PROGRESS));
    expect(await labels(IN_PROGRESS)).not.toContain('paused');
  });

  it('stops the time tracking when the task is done, and counts nothing while closed', async () => {
    const { forge, service } = setup();
    const done = await written(service.markDone(task(IN_PROGRESS)));
    expect(done.task.timeTracking).toEqual({
      running: false,
      intervals: [{ from: START, to: forge.now() }],
    });
  });
});

describe('assignment', () => {
  it('assign sets exactly that assignee, and null removes every assignee', async () => {
    const { service, assignees } = setup();
    const { task: detail } = await written(service.assign(task(BOBS), ' alice '));
    expect(await assignees(BOBS)).toEqual(['alice']);
    expect(detail.assignee?.login).toBe('alice');

    const cleared = await written(service.assign(task(BOBS), null));
    expect(await assignees(BOBS)).toEqual([]);
    expect(cleared.task.assignee).toBeNull();
  });

  it('assign refuses a blank login', async () => {
    const { service, assignees } = setup();
    expect(await service.assign(task(BOBS), ' ​ ')).toMatchObject({
      ok: false,
      code: 'invalid-assignee',
    });
    expect(await assignees(BOBS)).toEqual(['bob']);
  });

  it('assign refuses a login the forge cannot assign, and keeps the assignee', async () => {
    const { service, assignees, invalidate } = setup();
    expect(await service.assign(task(BOBS), ' nobody ')).toEqual({
      ok: false,
      code: 'invalid-assignee',
      message:
        'nobody cannot be assigned to the tasks of github.com/acme/api: the forge has no such user.',
      details: { value: 'nobody' },
    });
    expect(await assignees(BOBS)).toEqual(['bob']);
    expect(invalidate).not.toHaveBeenCalled();
  });

  it('assignMe replaces the assignee with the current user, status untouched', async () => {
    const { service, assignees, labels } = setup();
    const { task: detail } = await written(service.assignMe(task(BOBS)));
    expect(await assignees(BOBS)).toEqual(['me']);
    expect(await labels(BOBS)).not.toContain('status:in-progress');
    expect(detail.status).toBe('todo');
  });
});

describe('block and unblock', () => {
  it('keeps the status label untouched while blocking and unblocking an in-progress task', async () => {
    const { service, labels, comments } = setup();

    const blocked = await written(service.block(task(IN_PROGRESS), 'Waiting for staging.'));
    expect(await labels(IN_PROGRESS)).toEqual([...LABELS, 'blocked', 'status:in-progress'].sort());
    expect(blocked.task).toMatchObject({ status: 'in-progress', blocked: true, ready: false });
    expect(await comments(IN_PROGRESS)).toEqual([formatBlockedComment('Waiting for staging.')]);
    expect(blocked.task.blockHistory).toMatchObject([
      { reason: 'Waiting for staging.', unblockedAt: null },
    ]);

    const unblocked = await written(service.unblock(task(IN_PROGRESS)));
    // Ready again: an in-progress task can be Ready for work.
    expect(await labels(IN_PROGRESS)).toEqual([...LABELS, 'ready', 'status:in-progress'].sort());
    expect(unblocked.task).toMatchObject({ status: 'in-progress', blocked: false });
    expect(await comments(IN_PROGRESS)).toEqual([
      formatBlockedComment('Waiting for staging.'),
      formatUnblockedComment(),
    ]);
  });

  it('posts the blocked comment before adding the label', async () => {
    const { forge, service } = setup();
    const order: string[] = [];
    vi.spyOn(forge, 'createComment').mockImplementation(async () => {
      order.push('comment');
      return Promise.resolve({ id: 'x', author: 'me', body: '', createdAt: '', updatedAt: '' });
    });
    vi.spyOn(forge, 'addLabels').mockImplementation(async (_path, _number, added) => {
      order.push(added.join(','));
      return Promise.resolve();
    });
    await written(service.block(task(TODO), 'Reason'));
    expect(order.filter((step) => step !== 'ready')).toEqual(['comment', 'blocked']);
  });

  it('updates Ready for work: blocked is not ready, unblocked is ready again', async () => {
    const { service, labels } = setup();
    const blocked = await written(service.block(task(TODO), 'Reason'));
    expect(blocked.task.ready).toBe(false);
    expect(await labels(TODO)).not.toContain('ready');
    const unblocked = await written(service.unblock(task(TODO)));
    expect(unblocked.task.ready).toBe(true);
    expect(await labels(TODO)).toContain('ready');
  });

  it.each([
    ['', false],
    [', from its own read when reading the issue again fails', true],
  ])(
    'reads readiness from the blocked issue while a backlog load still syncs the task%s',
    async (_, rereadFails) => {
      const { forge, service, taskReads, labels } = setup();
      // The backlog sync of the task holds its ready label write until the block is written.
      let release = (): void => undefined;
      const held = new Promise<void>((resolve) => (release = resolve));
      const addLabels = forge.addLabels.bind(forge);
      let holding = true;
      vi.spyOn(forge, 'addLabels').mockImplementation(async (path, number, added) => {
        if (holding && number === TODO && added.includes('ready')) {
          holding = false;
          await held;
        }
        return addLabels(path, number, added);
      });
      // The held sync is released once the block's read of the task saw the blocked issue: by then
      // that read is already syncing.
      const getIssue = forge.getIssue.bind(forge);
      let blockedReads = 0;
      vi.spyOn(forge, 'getIssue').mockImplementation(async (path, number) => {
        const read = await getIssue(path, number);
        if (number === TODO && read.labels.includes('blocked')) {
          blockedReads += 1;
          if (blockedReads === 1) setTimeout(release, 0);
          else if (blockedReads === 2 && rereadFails) throw new Error('Rate limited');
        }
        return read;
      });
      const backlog = taskReads.listBacklog();
      await vi.waitFor(() => expect(holding).toBe(false));

      const blocking = service.block(task(TODO), 'Reason');
      const blocked = await written(blocking);
      await backlog;

      expect(blocked.task).toMatchObject({ blocked: true, ready: false });
      if (rereadFails) {
        // Synced from a snapshot read before the stale sync added it, the ready label stays until
        // the next read of the task from the forge.
        expect(await labels(TODO)).toContain('ready');
        taskReads.invalidate(API);
        await taskReads.getTask(task(TODO));
      }
      expect(await labels(TODO)).toContain('blocked');
      expect(await labels(TODO)).not.toContain('ready');
    },
  );

  it('refuses a blank reason, an already blocked task and a task that is not blocked', async () => {
    const { service, comments } = setup();
    expect(await service.block(task(TODO), ' \n ')).toMatchObject({
      ok: false,
      code: 'reason-required',
    });
    expect(await service.block(task(BLOCKED), 'Again')).toMatchObject({
      ok: false,
      code: 'already-blocked',
      details: { task: task(BLOCKED) },
    });
    expect(await service.unblock(task(TODO))).toMatchObject({
      ok: false,
      code: 'not-blocked',
      details: { task: task(TODO) },
    });
    expect(await comments(TODO)).toEqual([]);
    expect(await comments(BLOCKED)).toEqual([]);
  });
});

describe('abandon', () => {
  it('posts the reason, adds abandoned and closes the issue as not planned', async () => {
    const { forge, service, issue, labels, comments } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    const { task: detail } = await written(service.abandon(task(IN_PROGRESS), 'Duplicate of #42.'));

    expect((await issue(IN_PROGRESS)).state).toBe('closed');
    expect(update).toHaveBeenCalledWith('acme/api', IN_PROGRESS, {
      state: 'closed',
      closeAsNotPlanned: true,
    });
    expect(await labels(IN_PROGRESS)).toEqual([...LABELS, 'abandoned'].sort());
    expect(await comments(IN_PROGRESS)).toEqual([formatAbandonedComment('Duplicate of #42.')]);
    expect(detail.status).toBe('abandoned');
    expect(detail.comments.map((comment) => comment.record)).toEqual([
      { kind: 'abandoned', reason: 'Duplicate of #42.' },
    ]);
  });

  it('writes the comment, then the labels, then closes the issue', async () => {
    const { forge, service } = setup();
    const order: string[] = [];
    const record = <A extends unknown[], R>(name: string, method: (...args: A) => Promise<R>) =>
      vi.fn(async (...args: A) => {
        order.push(name);
        return method(...args);
      });
    forge.createComment = record('comment', forge.createComment.bind(forge));
    forge.addLabels = record('add', forge.addLabels.bind(forge));
    forge.removeLabels = record('remove', forge.removeLabels.bind(forge));
    forge.updateIssue = record('close', forge.updateIssue.bind(forge));
    await written(service.abandon(task(IN_PROGRESS), 'Reason'));
    expect(order.slice(0, 4)).toEqual(['comment', 'remove', 'add', 'close']);
  });

  it('marks a closed task abandoned, changing its close reason', async () => {
    const { forge, service } = setup();
    const update = vi.spyOn(forge, 'updateIssue');
    const { task: detail } = await written(service.abandon(task(DONE), 'Not needed.'));
    expect(detail.status).toBe('abandoned');
    expect(update).toHaveBeenCalledWith('acme/api', DONE, {
      state: 'closed',
      closeAsNotPlanned: true,
    });
  });

  it('refuses a blank reason', async () => {
    const { service, issue, comments } = setup();
    expect(await service.abandon(task(TODO), '​')).toMatchObject({
      ok: false,
      code: 'reason-required',
    });
    expect((await issue(TODO)).state).toBe('open');
    expect(await comments(TODO)).toEqual([]);
  });
});

describe('comment', () => {
  it('posts the Markdown as written and returns the task with it', async () => {
    const { service, comments } = setup();
    const markdown = 'Looks **good**.\n\n- one\n- two';
    const { task: detail } = await written(service.comment(task(TODO), markdown));
    expect(await comments(TODO)).toEqual([markdown]);
    expect(detail.comments).toMatchObject([{ body: markdown, generated: false, record: null }]);
  });

  it('refuses a blank comment', async () => {
    const { service, comments } = setup();
    expect(await service.comment(task(TODO), '  ')).toMatchObject({
      ok: false,
      code: 'empty-comment',
    });
    expect(await comments(TODO)).toEqual([]);
  });
});

describe('a write that fails halfway', () => {
  it('block: the label add fails after the comment, and reads show the comment only', async () => {
    const { forge, service, taskReads } = setup();
    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { comments: [] } });
    vi.spyOn(forge, 'addLabels').mockRejectedValueOnce(new Error('The forge is down.'));

    await expect(service.block(task(TODO), 'Waiting for staging.')).rejects.toThrow(
      'The forge is down.',
    );

    const read = await written(taskReads.getTask(task(TODO)));
    expect(read.task.blocked).toBe(false);
    expect(read.task.comments.map((comment) => comment.body)).toEqual([
      formatBlockedComment('Waiting for staging.'),
    ]);
  });

  it('unblock: the comment fails after the label removal, and reads show the task unblocked', async () => {
    const { forge, service, taskReads, comments } = setup();
    await written(service.block(task(TODO), 'Waiting for staging.'));
    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { blocked: true } });
    vi.spyOn(forge, 'createComment').mockRejectedValueOnce(new Error('The forge is down.'));

    await expect(service.unblock(task(TODO))).rejects.toThrow('The forge is down.');

    expect(await taskReads.getTask(task(TODO))).toMatchObject({ task: { blocked: false } });
    expect(await comments(TODO)).toEqual([formatBlockedComment('Waiting for staging.')]);
  });
});

describe('listAssignableUsers', () => {
  it('lists the users the forge offers, and refuses an unfollowed repository', async () => {
    const { service } = setup();
    expect(await service.listAssignableUsers(API)).toMatchObject({
      ok: true,
      users: [{ login: 'alice' }, { login: 'bob' }, { login: 'me' }],
    });
    expect(await service.listAssignableUsers(OTHER)).toMatchObject({
      ok: false,
      code: 'unknown-repo',
    });
  });
});

describe('every action', () => {
  const actions: [string, (service: TaskWorkflowService, ref: TaskRef) => Promise<unknown>][] = [
    ['start', (service, ref) => service.start(ref)],
    ['pause', (service, ref) => service.pause(ref)],
    ['resume', (service, ref) => service.resume(ref)],
    ['moveToTodo', (service, ref) => service.moveToTodo(ref)],
    ['markDone', (service, ref) => service.markDone(ref)],
    ['reopen', (service, ref) => service.reopen(ref)],
    ['assign', (service, ref) => service.assign(ref, 'alice')],
    ['assignMe', (service, ref) => service.assignMe(ref)],
    ['block', (service, ref) => service.block(ref, 'Reason')],
    ['unblock', (service, ref) => service.unblock(ref)],
    ['abandon', (service, ref) => service.abandon(ref, 'Reason')],
    ['comment', (service, ref) => service.comment(ref, 'Hello')],
  ];

  it.each(actions)('%s refuses an unfollowed repository and an unknown issue', async (_, act) => {
    const { service } = setup();
    expect(await act(service, { repo: OTHER, number: 1 })).toMatchObject({
      ok: false,
      code: 'unknown-repo',
    });
    expect(await act(service, task(99))).toMatchObject({
      ok: false,
      code: 'task-not-found',
      details: { task: task(99) },
    });
  });
});

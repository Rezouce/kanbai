import { mkdtemp, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import {
  createFakeForge,
  createFileUserConfigStore,
  createKanbaiServices,
  formatIssueBody,
  formatMilestoneDescription,
  ForgeError,
  type FakeForgeSeed,
} from '@kanbai/core';
import { afterEach, beforeEach, describe, expect, it, onTestFinished, vi } from 'vitest';
import {
  runCli,
  type CliErrorOutput,
  type CliRuntime,
  type CliServices,
  type SprintAddOutput,
  type SprintCapacityOutput,
  type SprintCheckOutput,
  type SprintListOutput,
  type SprintQueueOutput,
  type SprintRemoveOutput,
  type SprintReportOutput,
  type SprintShowOutput,
  type SprintTimeOutput,
  type TaskOutput,
} from './index.js';

const RULES_YAML = `version: 1
types:
  bugfix: { storyPoints: optional }
  feature-development: { storyPoints: required }
`;

const BODY = formatIssueBody({ description: 'Do it.', definitionOfDone: ['It is done'] });
const T0 = '2026-11-02T09:00:00Z';

/** Ready bugfixes and one feature without its Definition of Done. */
const seed: FakeForgeSeed = {
  // Not "me": `--assignee @me` must find the current user, not a login spelled "me".
  currentUser: { login: 'dana', name: 'Dana', avatarUrl: '' },
  repos: [
    {
      path: 'acme/api',
      files: { '.kanbai.yaml': RULES_YAML },
      issues: [
        { number: 1, title: 'Fix login', body: BODY, labels: ['type:bugfix', 'sp:3'] },
        { number: 2, title: 'Fix export', body: BODY, labels: ['type:bugfix', 'sp:2'] },
        {
          number: 3,
          title: 'Audit log',
          body: formatIssueBody({ description: 'Do it.', definitionOfDone: [] }),
          labels: ['type:feature-development', 'sp:5'],
        },
        { number: 4, title: 'Fix typo', body: BODY, labels: ['type:bugfix'] },
        { number: 5, title: 'Fix crash', body: BODY, labels: ['type:bugfix', 'sp:1'] },
      ].map((issue) => ({ ...issue, labels: [...issue.labels, 'priority:normal'], createdAt: T0 })),
    },
  ],
};

let dir: string;
let forge: ReturnType<typeof createFakeForge>;
let services: CliServices;
let runtime: CliRuntime;
let stdout: string;
let stderr: string;

beforeEach(async () => {
  dir = await mkdtemp(join(tmpdir(), 'kanbai-sprint-'));
  const configFile = join(dir, 'config.json');
  await writeFile(
    configFile,
    JSON.stringify({
      version: 1,
      repos: [{ forge: 'github', host: 'github.com', path: 'acme/api' }],
    }),
  );
  // One fake forge for every run of a test: what a command writes is there for the next.
  forge = createFakeForge(seed);
  services = createKanbaiServices({
    config: createFileUserConfigStore(configFile),
    forgeProvider: () => forge,
  });
  runtime = {
    stdout: (text) => (stdout += text),
    stderr: (text) => (stderr += text),
    env: {},
    cwd: dir,
    services: () => Promise.resolve(services),
  };
});

afterEach(async () => {
  await rm(dir, { recursive: true, force: true });
});

async function run(argv: string[]): Promise<{ code: number; stdout: string; stderr: string }> {
  stdout = '';
  stderr = '';
  const code = await runCli(argv, runtime);
  return { code, stdout, stderr };
}

async function runJson<T>(argv: string[]): Promise<T> {
  const result = await run([...argv, '--json']);
  expect(result.stderr).toBe('');
  expect(result.code).toBe(0);
  return JSON.parse(result.stdout) as T;
}

async function runJsonError(argv: string[], exitCode: number): Promise<CliErrorOutput['error']> {
  const result = await run([...argv, '--json']);
  expect(result.code).toBe(exitCode);
  expect(result.stdout).toBe('');
  return (JSON.parse(result.stderr) as CliErrorOutput).error;
}

const ref = (number: number) => ({
  repo: { forge: 'github', host: 'github.com', path: 'acme/api' } as const,
  number,
});

/** Starts sprint 1 the way the web UI does: through the service, not the CLI. */
async function startSprint(): Promise<void> {
  const result = await services.sprints.start({
    selections: [
      { ref: ref(1), plannedSp: 3 },
      { ref: ref(2), plannedSp: 1 },
    ],
  });
  expect(result).toMatchObject({ ok: true, sprint: 1 });
}

/** Closes the active sprint the way the web UI does. */
async function closeSprint(): Promise<void> {
  const result = await services.sprints.close({
    sprint: 1,
    entries: [
      { ref: ref(1), doneSp: 3, remainingSp: 0 },
      { ref: ref(2), doneSp: 1, remainingSp: 1 },
      { ref: ref(5), doneSp: 0, remainingSp: 2, comment: 'Harder than it looked.' },
    ],
  });
  expect(result).toMatchObject({ ok: true, sprint: 1 });
}

describe('kanbai sprint', () => {
  it('cannot start or close a sprint: that is done in the web UI', async () => {
    for (const command of ['start', 'close', 'closing']) {
      const result = await run(['sprint', command, 'acme/api#1']);
      expect(result.code, command).toBe(2);
      expect(result.stderr, command).toContain(`unknown command '${command}'`);
    }
    expect((await run(['sprint', '--help'])).stdout).not.toMatch(
      /^ {2}(start|close|closing)[ [\]]/m,
    );
  });

  it('lists, shows, adds to and reports on sprints', async () => {
    expect((await runJson<SprintListOutput>(['sprint', 'list'])).sprints).toEqual([]);
    expect((await run(['sprint', 'list'])).stdout).toContain('Sprints are started in the web UI');

    await startSprint();
    const list = await runJson<SprintListOutput>(['sprint', 'list']);
    expect(list.sprints).toMatchObject([{ number: 1, state: 'active' }]);
    expect((await run(['sprint', 'list'])).stdout).toMatch(/^Sprint 1 {2}active {2}started /);

    const added = await runJson<SprintAddOutput>(['sprint', 'add', 'acme/api#5']);
    expect(added).toMatchObject({ sprint: 1, milestoneCreated: false });
    expect(added.task.milestone).toBe('Sprint 1');

    await runJson<TaskOutput>(['done', 'acme/api#1']);
    const board = await runJson<SprintShowOutput>(['sprint', 'show']);
    expect(board.sprint?.number).toBe(1);
    expect(board.tasks.map((task) => [task.ref, task.status, task.planned])).toEqual(
      expect.arrayContaining([
        ['acme/api#1', 'done', true],
        ['acme/api#5', 'todo', false],
      ]),
    );
    // The filters of the Kanban: repository, type, assignee.
    await runJson<TaskOutput>(['assign', 'acme/api#2', '--me']);
    const mine = await runJson<SprintShowOutput>(['sprint', 'show', '--assignee', '@me']);
    expect(mine.tasks.map((task) => task.ref)).toEqual(['acme/api#2']);
    const others = await runJson<SprintShowOutput>(['sprint', 'show', '1', '--unassigned']);
    expect(others.tasks.map((task) => task.ref)).not.toContain('acme/api#2');
    const untyped = await runJson<SprintShowOutput>(['sprint', 'show', '--untyped']);
    expect(untyped.tasks).toEqual([]);
    expect((await runJsonError(['sprint', 'show', '--repo', 'acme/apj'], 1)).code).toBe(
      'not-followed',
    );

    const boardText = (await run(['sprint', 'show'])).stdout;
    expect(boardText).toContain('## Done (1)');
    expect(boardText).toContain('Not planned: acme/api#5');

    await closeSprint();
    const report = await runJson<SprintReportOutput>(['sprint', 'report']);
    expect(report).toMatchObject({ sprint: 1, state: 'closed' });
    expect(report.rows.map((row) => [row.ref.number, row.doneSp, row.remainingSp])).toEqual([
      [1, 3, 0],
      [2, 1, 1],
      [5, 0, 2],
    ]);
    const filtered = await runJson<SprintReportOutput>([
      'sprint',
      'report',
      '1',
      '--status',
      'done',
    ]);
    expect(filtered.rows.map((row) => row.ref.number)).toEqual([1]);
    expect((await run(['sprint', 'report', '1'])).stdout).toContain(
      'closing: Harder than it looked.',
    );
    const confluence = (await run(['sprint', 'report', '1', '--format', 'confluence'])).stdout;
    expect(confluence).toMatch(/^<table><tbody><tr><th>Project<\/th>.*<\/table>\n$/);
    expect([...confluence.matchAll(/>#(\d+)</g)].map(([, n]) => n)).toEqual(['1', '2', '5']);
    expect(confluence).toContain('<strong>Closing:</strong> Harder than it looked.');
    expect(
      (await runJsonError(['sprint', 'report', '--format', 'confluence', '--json'], 2)).code,
    ).toBe('usage');
    // --format text is the default: with --json, the same JSON document.
    expect(await runJson<SprintReportOutput>(['sprint', 'report', '--format', 'text'])).toEqual(
      report,
    );

    const capacity = await runJson<SprintCapacityOutput>(['sprint', 'capacity']);
    expect(capacity.sprints).toMatchObject([{ sprint: 1, plannedDoneSp: 4, notPlannedDoneSp: 0 }]);
    expect(capacity.sprints[0]?.figures).toMatchObject({
      doneSp: 4,
      notPlannedShare: 0,
      incomplete: false,
    });
    expect(await runJsonError(['sprint', 'capacity', '--last', '0'], 2)).toMatchObject({
      code: 'usage',
      message: expect.stringContaining('The --last value is a positive integer') as string,
    });
    expect((await run(['sprint', 'capacity', '--help'])).stdout).toContain(
      'leave out the Abandoned tasks',
    );
    const text = (await run(['sprint', 'capacity'])).stdout;
    expect(text).toContain('total Done 4 SP (0 % Not planned)');
    expect(text).toMatch(/estimated 6 SP, revised 7 SP \(\+17 %\)/);
    const consistency = await runJson<SprintCheckOutput>(['sprint', 'check', '1']);
    expect(consistency.mismatches).toEqual([]);
  });

  it('reads as many closed sprints as --last asks, and tells the incomplete ones', async () => {
    const values = {
      planned: true,
      statusAtStart: 'todo',
      statusAtEnd: 'done',
      estimatedSpAtStart: 2,
      plannedSp: 2,
      doneSp: 2,
      remainingSp: 0,
      revisedTotal: 2,
    } as const;
    const bySprint: Partial<Record<number, object>> = {
      3: { estimatedSpAtStart: null, plannedSp: null, doneSp: 0, revisedTotal: 0 },
      5: { doneSp: 13, revisedTotal: 13 },
    };
    const closedByHand = 4;
    const milestones = [1, 2, 3, 4, 5].map((sprint) => ({
      title: `Sprint ${String(sprint)}`,
      state: 'closed' as const,
      description:
        sprint === closedByHand
          ? ''
          : formatMilestoneDescription({
              startedOn: '2026-10-01',
              closedOn: '2026-10-15',
              summary: {
                sprint,
                rows: [{ issue: sprint, title: 'Old', ...values, ...bySprint[sprint] }],
              },
            }),
    }));
    const closed = (number: number, milestone: string) => ({
      number,
      title: 'Old',
      body: BODY,
      state: 'closed' as const,
      milestone,
    });
    const taskWithoutClosingValues = closed(6, 'Sprint 5');
    forge = createFakeForge({
      repos: [
        {
          path: 'acme/api',
          files: { '.kanbai.yaml': RULES_YAML },
          milestones,
          issues: [
            ...[1, 2, 3, 4, 5].map((number) => closed(number, `Sprint ${String(number)}`)),
            taskWithoutClosingValues,
          ],
        },
      ],
    });
    const numbers = async (...argv: string[]) =>
      (await runJson<SprintCapacityOutput>(['sprint', 'capacity', ...argv])).sprints.map(
        ({ sprint }) => sprint,
      );
    expect(await numbers()).toEqual([5, 4, 3, 2]);
    expect(await numbers('--last', '2')).toEqual([5, 4]);
    expect(await numbers('--last', '8')).toEqual([5, 4, 3, 2, 1]);

    const { stdout, stderr } = await run(['sprint', 'capacity']);
    expect(stderr).toContain('acme/api#6');
    const lines = stdout.split('\n');
    expect(lines[0]).toMatch(/^Sprint 5 .*total Done 13 SP.* incomplete$/);
    expect(lines[1]).toMatch(/^Sprint 4 .*figures cannot be read$/);
    expect(lines[2]).toContain('estimated 0 SP, revised 0 SP (-)');
    expect(lines[2]?.indexOf('estimated')).toBe(lines[0]?.indexOf('estimated'));
    expect(lines[2]).toMatch(/^Sprint 3 .*total Done 0 SP \(- Not planned\)/);
    expect(lines[2]).not.toContain('incomplete');
    expect(lines[4]).toBe(
      'Capacity: sprint 5: 13 SP, sprint 4: unknown, counted as 0 SP, sprint 3: 0 SP, sprint 2: 2 SP (average 3.75 SP).',
    );
  });

  it('adds a task that is not Ready: here a feature without its Definition of Done', async () => {
    await startSprint();
    const added = await runJson<SprintAddOutput>(['sprint', 'add', 'acme/api#3']);
    expect(added).toMatchObject({ sprint: 1, task: { milestone: 'Sprint 1', ready: false } });
  });

  it('takes a task out of the active sprint', async () => {
    await startSprint();
    const removed = await runJson<SprintRemoveOutput>(['sprint', 'remove', 'acme/api#1']);
    expect(removed).toMatchObject({ sprint: 1, team: null, task: { milestone: null } });
    expect(removed.task.sprintHistory).toEqual([
      expect.objectContaining({ sprint: 1, removed: true }),
    ]);
    expect((await runJsonError(['sprint', 'remove', 'acme/api#1'], 1)).code).toBe('not-in-sprint');
  });

  it('queues a task for the next sprint and takes it out', async () => {
    const queued = await runJson<SprintQueueOutput>(['sprint', 'queue', 'acme/api#5']);
    expect(queued).toMatchObject({ team: null, label: 'next-sprint', task: { nextSprint: true } });
    expect((await run(['sprint', 'unqueue', 'acme/api#5'])).stdout).toBe(
      'Took acme/api#5 out of the next sprint.\n',
    );
    expect((await runJsonError(['sprint', 'unqueue', 'acme/api#5'], 1)).code).toBe(
      'not-in-next-sprint',
    );
  });
});

describe('kanbai sprint time', () => {
  it('shows the working hours tracked up to now, then the hours written at closing', async () => {
    // The fake forge and the services both read the system clock: move it for both.
    vi.useFakeTimers({ toFake: ['Date'], now: Date.parse('2026-12-01T09:00:00Z') });
    onTestFinished(() => {
      vi.useRealTimers();
    });
    const later = (hours: number) => vi.setSystemTime(Date.now() + hours * 3_600_000);
    await startSprint();
    later(1);
    await runJson<TaskOutput>(['start', 'acme/api#1']);
    later(3);
    await runJson<TaskOutput>(['pause', 'acme/api#1']);
    later(10);

    const live = await runJson<SprintTimeOutput>(['sprint', 'time']);
    expect(live).toMatchObject({
      sprint: 1,
      source: 'live',
      users: [{ login: 'dana', trackedHours: 3 }],
      groups: [{ type: 'bugfix', trackedHours: 3 }],
    });
    expect((await run(['sprint', 'time'])).stdout).toContain('@dana  3h 00m');

    await runJson<TaskOutput>(['done', 'acme/api#1']);
    const closed = await services.sprints.close({
      sprint: 1,
      entries: [
        { ref: ref(1), doneSp: 3, remainingSp: 0 },
        { ref: ref(2), doneSp: 1, remainingSp: 1 },
      ],
      // The pause came half an hour late.
      hours: [{ ref: ref(1), hours: 2.5 }],
    });
    expect(closed).toMatchObject({ ok: true });
    const report = await runJson<SprintTimeOutput>(['sprint', 'time', '1']);
    expect(report).toMatchObject({
      source: 'closing',
      users: [{ login: 'dana', trackedHours: 2.5 }],
      groups: [{ type: 'bugfix', trackedHours: 2.5 }],
    });
    expect((await run(['sprint', 'time', '1'])).stdout).toContain('acme/api  bugfix  2h 30m');
    expect((await runJsonError(['sprint', 'time', '7'], 1)).code).toBe('sprint-not-found');
  });
});

describe('kanbai create --active-sprint', () => {
  it('creates the task in the active sprint, as Not planned', async () => {
    const create = [
      'create',
      '--repo',
      'acme/api',
      '--title',
      'Audit export',
      '--type',
      'feature-development',
      '--dod',
      'Exported',
      '--active-sprint',
    ];
    expect((await runJsonError(create, 1)).code).toBe('no-active-sprint');

    await startSprint();
    expect((await runJsonError(create, 1)).code).toBe('missing-story-points');
    const added = await runJson<SprintAddOutput>([...create, '--story-points', '2']);
    expect(added).toMatchObject({ sprint: 1, team: null, milestoneCreated: false });
    expect(added.task).toMatchObject({
      title: 'Audit export',
      milestone: 'Sprint 1',
      ready: true,
    });
    expect(
      (await run([...create, '--title', 'Audit import', '--story-points', '1'])).stdout,
    ).toMatch(/^Created acme\/api#\d+ · Audit import in Sprint 1 \(Not planned\)\n/);

    const board = await runJson<SprintShowOutput>(['sprint', 'show']);
    expect(board.tasks.find((task) => task.ref === added.task.ref)).toMatchObject({
      planned: false,
    });
  });

  it('exits 3 with sprint-add-incomplete, naming the created task, when adding it fails', async () => {
    await startSprint();
    vi.spyOn(forge, 'createComment').mockRejectedValueOnce(
      new ForgeError('GitHub is down.', { forge: 'github', host: 'github.com', status: 503 }),
    );
    const error = await runJsonError(
      [
        'create',
        '--repo',
        'acme/api',
        '--title',
        'Audit export',
        '--type',
        'bugfix',
        '--dod',
        'Exported',
        '--active-sprint',
      ],
      3,
    );
    expect(error).toMatchObject({
      code: 'sprint-add-incomplete',
      details: {
        forge: 'github',
        host: 'github.com',
        status: 503,
        sprint: 1,
        task: { repo: { path: 'acme/api' } },
        step: 'attached',
      },
    });
    // The task exists: running the command again would create a second one.
    const board = await runJson<SprintShowOutput>(['sprint', 'show']);
    expect(board.tasks.filter((task) => task.title === 'Audit export')).toHaveLength(1);
  });
});

describe('kanbai sprint errors', () => {
  it('answers with no active sprint and unknown sprints', async () => {
    expect(await runJson<SprintShowOutput>(['sprint', 'show'])).toMatchObject({ sprint: null });
    expect((await run(['sprint', 'show'])).stdout).toContain('No active sprint.');
    expect((await runJsonError(['sprint', 'show', '7'], 1)).code).toBe('sprint-not-found');
    expect((await runJsonError(['sprint', 'report'], 1)).code).toBe('no-sprint');
    expect((await runJsonError(['sprint', 'add', 'acme/api#1'], 1)).code).toBe('no-active-sprint');
    expect((await runJsonError(['sprint', 'check', '0'], 2)).code).toBe('usage');
  });
});

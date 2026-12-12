import { fileURLToPath } from 'node:url';
import { describe, expect, it, vi } from 'vitest';
import { withBundles, type BundledForgeOptions } from '../../test/bundled-forge.js';
import type { UserConfig, UserConfigStore } from '../config/user-config.js';
import type { RepoRef } from '../domain/types.js';
import { ForgeError, ForgeNotFoundError } from '../forge/errors.js';
import { createFakeForge, type FakeForge } from '../forge/fake-forge.js';
import { loadFakeForgeSeed } from '../forge/fake-forge-seed.js';
import type { ForgeClient } from '../forge/forge-client.js';
import { createKanbaiServices } from './composition.js';

const BASIC_SEED = fileURLToPath(new URL('../../test/fixtures/basic-seed.json', import.meta.url));

const API: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/api' };
const WEB: RepoRef = { forge: 'github', host: 'github.com', path: 'acme/web' };

function memoryStore(repos: readonly RepoRef[]): UserConfigStore {
  const config: UserConfig = { version: 1, repos: [...repos] };
  return { read: () => Promise.resolve(config), write: () => Promise.resolve() };
}

/** Counts the calls of each fine-grained method. */
function counting(forge: ForgeClient): { client: ForgeClient; calls: Map<string, number> } {
  const calls = new Map<string, number>();
  const client = new Proxy(forge, {
    get(target, property, receiver) {
      const value: unknown = Reflect.get(target, property, receiver);
      if (typeof value !== 'function') return value;
      return (...args: unknown[]): unknown => {
        calls.set(String(property), (calls.get(String(property)) ?? 0) + 1);
        return (value as (...args: unknown[]) => unknown).apply(target, args);
      };
    },
  });
  return { client, calls };
}

/**
 * Services on the basic seed, with bundle reads when `bundles` is given. `calls` counts the forge
 * methods the services call, not those a bundle is made of.
 */
async function services(bundles?: BundledForgeOptions) {
  // A manual clock: readiness writes stamp the same times with or without bundles.
  const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
    now: '2026-12-01T10:00:00Z',
  });
  const bundled = bundles === undefined ? undefined : withBundles(fake, bundles);
  const { client, calls } = counting(bundled?.client ?? fake);
  return {
    ...createKanbaiServices({ config: memoryStore([API, WEB]), forgeProvider: () => client }),
    fake,
    calls,
    bundleCalls: bundled?.calls ?? [],
  };
}

type Services = Awaited<ReturnType<typeof services>>;

/** What the three task screens show: Backlog, Kanban, and a few task pages. */
async function screens(s: Services) {
  const backlog = await Promise.all([
    s.taskReads.listBacklog(),
    s.repositories.listCached(),
    s.sprints.listSprints(),
  ]);
  const kanban = await s.sprints.sprintBoard();
  const tasks = await Promise.all(
    [3, 5, 7, 999].map((number) => s.taskReads.getTask({ repo: API, number })),
  );
  const webTask = await s.taskReads.getTask({ repo: WEB, number: 1 });
  return { backlog, kanban, tasks, webTask };
}

describe('Task screens on a forge with bundle reads', () => {
  it('show what they show without bundles: tasks, statuses, comments, planned or not, warnings', async () => {
    const plain = await services();
    const bundled = await services({});

    const expected = await screens(plain);
    const got = await screens(bundled);

    expect(got).toEqual(expected);
    expect(expected.kanban).toMatchObject({ ok: true });
    expect(expected.tasks[3]).toMatchObject({ ok: false, code: 'task-not-found' });
    expect(bundled.bundleCalls).toEqual(expect.arrayContaining(['backlog', 'task']));
    // The bundles replaced the fine-grained reads they hold.
    expect(bundled.calls.get('listOpenIssues') ?? 0).toBe(0);
  });

  it('read the sprint board in one bundle and its comments with the fine-grained method when left out', async () => {
    const plain = await services();
    const bundled = await services({ withoutSprintComments: true });
    const cold = await services({});

    const expected = await plain.sprints.sprintBoard();

    expect(await bundled.sprints.sprintBoard()).toEqual(expected);
    expect(bundled.bundleCalls).toContain('sprintBoard');
    expect(bundled.calls.get('listComments')).toBe(plain.calls.get('listComments'));
    expect(await cold.sprints.sprintBoard()).toEqual(expected);
    expect(cold.calls.get('listComments') ?? 0).toBe(0);
    expect(cold.calls.get('listIssuesByMilestone') ?? 0).toBe(0);
  });

  it('provision the labels with those of the bundle when the repository list cached the rules first', async () => {
    // The Kanban screen lists the repositories at the same time as it reads the board.
    const plain = await services();
    const cold = await services({});

    const expected = await Promise.all([
      plain.sprints.sprintBoard(),
      plain.repositories.listCached(),
    ]);

    expect(await Promise.all([cold.sprints.sprintBoard(), cold.repositories.listCached()])).toEqual(
      expected,
    );
    expect(cold.bundleCalls).toContain('sprintBoard');
    expect(cold.calls.get('listLabels') ?? 0).toBe(0);
    expect(plain.calls.get('listLabels')).toBeGreaterThan(0);
  });

  it('read a repository over the fine-grained methods when its bundle fails, never as missing', async () => {
    const plain = await services();
    const missing = new ForgeNotFoundError('acme/web not found (renamed).', {
      forge: 'github',
      host: 'github.com',
      status: 404,
    });
    const oneFails = await services({
      failing: (_kind, path) => (path === WEB.path ? missing : undefined),
    });
    const allFail = await services({
      failingAll: () =>
        new ForgeError('Timeout.', { forge: 'github', host: 'github.com', status: 502 }),
    });

    const expected = await screens(plain);

    expect(await screens(oneFails)).toEqual(expected);
    expect(await screens(allFail)).toEqual(expected);
    expect(oneFails.bundleCalls.length).toBeGreaterThan(0);
  });

  it('keep the rules and milestones of a repository whose task bundle fails with "not found"', async () => {
    // A part of the bundle that answers 404 (an event read) is no missing repository.
    const notFound = new ForgeNotFoundError('Issue events not found.', {
      forge: 'github',
      host: 'github.com',
      status: 404,
    });
    const s = await services({ failing: (kind) => (kind === 'task' ? notFound : undefined) });
    const plain = await services();

    const task = await s.taskReads.getTask({ repo: API, number: 3 });

    expect(task).toEqual(await plain.taskReads.getTask({ repo: API, number: 3 }));
    expect(task).toMatchObject({ ok: true });
    expect(await s.repositories.getRules(API)).toMatchObject({ ok: true });
    expect(await s.taskReads.listMilestones(API)).toEqual(
      await plain.taskReads.listMilestones(API),
    );
  });
});

/**
 * Services on the basic seed with bundle reads, whose `listMilestones` fails while `broken` is
 * set. `calls` counts the fine-grained methods the services call.
 */
async function withBrokenMilestones() {
  const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
    now: '2026-12-01T10:00:00Z',
  });
  const state = { broken: false };
  const forge = new Proxy(fake, {
    get(target, property, receiver) {
      if (property === 'listMilestones') {
        return (path: string) =>
          state.broken
            ? Promise.reject(
                new ForgeError('Timeout.', { forge: 'github', host: 'github.com', status: 502 }),
              )
            : target.listMilestones(path);
      }
      const value: unknown = Reflect.get(target, property, receiver);
      return typeof value === 'function' ? (value.bind(target) as unknown) : value;
    },
  });
  const bundled = withBundles(forge, {
    failing: (kind) =>
      kind === 'task' && state.broken
        ? new ForgeError('Timeout.', { forge: 'github', host: 'github.com', status: 502 })
        : undefined,
  });
  const { client, calls } = counting(bundled.client);
  return {
    ...createKanbaiServices({ config: memoryStore([API, WEB]), forgeProvider: () => client }),
    calls,
    state,
  };
}

/** Collects the unhandled rejections of the process while `run` runs, and a moment after. */
async function unhandledDuring(run: () => Promise<unknown>): Promise<unknown[]> {
  const rejections: unknown[] = [];
  const listener = (reason: unknown) => rejections.push(reason);
  process.on('unhandledRejection', listener);
  try {
    await run();
    await new Promise((resolve) => setTimeout(resolve, 20));
  } finally {
    process.off('unhandledRejection', listener);
  }
  return rejections;
}

describe('Task screens on milestones already cached', () => {
  it('open the Backlog after the Kanban without reading the milestones again', async () => {
    const s = await withBrokenMilestones();
    await s.sprints.sprintBoard();
    const before = s.calls.get('listMilestones') ?? 0;
    s.state.broken = true;

    const rejections = await unhandledDuring(() => s.taskReads.listBacklog());

    expect(s.calls.get('listMilestones') ?? 0).toBe(before);
    expect(rejections).toEqual([]);
  });

  it('open a task whose bundle fails after the Kanban without reading the milestones again', async () => {
    const s = await withBrokenMilestones();
    await s.sprints.sprintBoard();
    const before = s.calls.get('listMilestones') ?? 0;
    s.state.broken = true;

    const rejections = await unhandledDuring(() => s.taskReads.getTask({ repo: API, number: 3 }));

    expect(s.calls.get('listMilestones') ?? 0).toBe(before);
    expect(rejections).toEqual([]);
  });
});

describe('A sprint board bundle answering after a write', () => {
  it.each([
    ['cold', false],
    ['opened after the Backlog', true],
  ])(
    'fills no cache the write dropped (%s): the Kanban shows the task as written',
    async (_name, warm) => {
      const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
        now: '2026-12-01T10:00:00Z',
      });
      const bundled = withBundles(fake);
      let release = (): void => undefined;
      const gate = new Promise<void>((resolve) => (release = resolve));
      let asked = (): void => undefined;
      const read = new Promise<void>((resolve) => (asked = resolve));
      // The bundle reads the forge at once, then answers when the gate opens.
      const client = new Proxy(bundled.client, {
        get(target, property, receiver) {
          const value: unknown = Reflect.get(target, property, receiver);
          const gated = ['readMultiRepoSprintBoard', 'readMultiRepoMilestoneIssues'];
          if (!gated.includes(String(property)) || typeof value !== 'function') return value;
          return async (...args: unknown[]): Promise<unknown> => {
            const answer: unknown = await (value as (...a: unknown[]) => Promise<unknown>)(...args);
            asked();
            await gate;
            return answer;
          };
        },
      });
      const s = createKanbaiServices({
        config: memoryStore([API, WEB]),
        forgeProvider: () => client,
      });
      const plain = await services();
      const expected = await plain.sprints.sprintBoard();
      const task = expected.ok ? expected.tasks.find((item) => item.repo.path === API.path) : null;
      if (task === null || task === undefined)
        throw new Error('The seed has no sprint task in API.');

      // After the Backlog, the milestones are cached and the bundle reads only the sprint issues.
      if (warm) await s.taskReads.listBacklog();
      const loading = s.sprints.sprintBoard();
      await read;
      await fake.updateIssue(API.path, task.number, { title: 'Written during the load' });
      s.taskReads.invalidate(API);
      release();
      await loading;
      const board = await s.sprints.sprintBoard();

      const shown = board.ok ? board.tasks.find((item) => item.ref === task.ref) : undefined;
      expect(shown?.title).toBe('Written during the load');
    },
  );
});

describe('A Kanban whose active sprint its bundle leaves out', () => {
  it('answers from the cache on the next visits, as without bundles', async () => {
    const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
      now: '2026-12-01T10:00:00Z',
    });
    const bundled = withBundles(fake, { leftOutSprints: (title) => title === 'Sprint 2' });
    const { client, calls } = counting(bundled.client);
    const s = createKanbaiServices({
      config: memoryStore([API, WEB]),
      forgeProvider: () => client,
    });

    const first = await s.sprints.sprintBoard();
    const reads = { bundles: bundled.calls.length, rest: [...calls] };
    const again = await s.sprints.sprintBoard();
    await s.sprints.sprintBoard();

    expect(first.ok && first.tasks.length).toBeGreaterThan(0);
    expect(again).toEqual(first);
    expect(bundled.calls.length).toBe(reads.bundles);
    expect([...calls]).toEqual(reads.rest);
  });

  it.each([
    ['its issues alone', false],
    ['a sprint board bundle', true],
  ])(
    'asks the bundle (%s) once for the sprint issues after the Backlog, not on every visit',
    async (_name, withoutMilestoneIssues) => {
      const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
        now: '2026-12-01T10:00:00Z',
      });
      const bundled = withBundles(fake, {
        leftOutSprints: (title) => title === 'Sprint 2',
        withoutMilestoneIssues,
      });
      const s = createKanbaiServices({
        config: memoryStore([API, WEB]),
        forgeProvider: () => bundled.client,
      });

      await s.taskReads.listBacklog();
      await s.sprints.sprintBoard();
      await s.sprints.sprintBoard();
      await s.sprints.sprintBoard();

      const sprintReads = bundled.calls.filter(
        (kind) => kind === 'sprintBoard' || kind === 'milestoneIssues',
      );
      expect(sprintReads).toEqual([withoutMilestoneIssues ? 'sprintBoard' : 'milestoneIssues']);
    },
  );
});

describe('A Kanban opened after the Backlog', () => {
  it.each([
    ['the active sprint', 'Sprint 2'],
    ['another open milestone', 'Release 9'],
  ])(
    'asks the bundle once when %s was deleted on the forge since, not on every visit',
    async (_name, gone) => {
      const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
        now: '2026-12-01T10:00:00Z',
      });
      await fake.createMilestone(API.path, { title: 'Release 9', description: '' });
      let deleted = false;
      // Deleted on the forge: no longer listed.
      const forge = new Proxy(fake, {
        get(target, property, receiver) {
          const value: unknown = Reflect.get(target, property, receiver);
          if (property !== 'listMilestones' || typeof value !== 'function') return value;
          return async (path: string) => {
            const milestones = await fake.listMilestones(path);
            return deleted
              ? milestones.filter((milestone) => milestone.title !== gone)
              : milestones;
          };
        },
      });
      const bundled = withBundles(forge, { withoutMilestoneIssues: true });
      const s = createKanbaiServices({
        config: memoryStore([API, WEB]),
        forgeProvider: () => bundled.client,
      });

      await s.taskReads.listBacklog();
      deleted = true;
      await s.sprints.sprintBoard();
      await s.sprints.sprintBoard();
      await s.sprints.sprintBoard();

      expect(bundled.calls.filter((kind) => kind === 'sprintBoard')).toHaveLength(1);
    },
  );

  it('asks the issues of the active sprint of the team only', async () => {
    const fake = createFakeForge(await loadFakeForgeSeed(BASIC_SEED), {
      now: '2026-12-01T10:00:00Z',
    });
    for (const title of ['Sprint 3 · api', 'Sprint 8 · web']) {
      await fake.createMilestone(API.path, { title, description: '' });
    }
    const bundled = withBundles(fake);
    const titles: string[] = [];
    const client = new Proxy(bundled.client, {
      get(target, property, receiver) {
        const value: unknown = Reflect.get(target, property, receiver);
        if (property !== 'readMultiRepoMilestoneIssues' || typeof value !== 'function') {
          return value;
        }
        return (paths: readonly string[], title: string): unknown => {
          titles.push(title);
          return (value as (p: readonly string[], t: string) => unknown)(paths, title);
        };
      },
    });
    const config: UserConfig = { version: 1, team: 'api', repos: [API, WEB] };
    const s = createKanbaiServices({
      config: { read: () => Promise.resolve(config), write: () => Promise.resolve() },
      forgeProvider: () => client,
    });

    await s.taskReads.listBacklog();
    const board = await s.sprints.sprintBoard();

    expect(board.ok && board.sprint?.number).toBe(3);
    expect(titles).toEqual(['Sprint 3 · api']);
  });
});

describe('Tasks the forge lists late, on a forge with bundle reads', () => {
  /**
   * The forge leaves `hidden` out of its listings of open issues and of milestone issues, as
   * GitHub does for a moment after a create or a change of milestone.
   */
  function listsLate(fake: FakeForge, hidden: ReadonlySet<number>): void {
    const openIssues = fake.listOpenIssues.bind(fake);
    vi.spyOn(fake, 'listOpenIssues').mockImplementation(async (path) =>
      (await openIssues(path)).filter((issue) => !hidden.has(issue.number)),
    );
    const milestoneIssues = fake.listIssuesByMilestone.bind(fake);
    vi.spyOn(fake, 'listIssuesByMilestone').mockImplementation(async (path, title) =>
      (await milestoneIssues(path, title)).filter((issue) => !hidden.has(issue.number)),
    );
  }

  it('show on the Backlog a task KanbAI just created', async () => {
    const s = await services({});
    const hidden = new Set<number>();
    listsLate(s.fake, hidden);

    const created = await s.taskWrites.createTask({
      repo: API,
      title: 'Document the rate limit',
      type: 'documentation',
      definitionOfDone: ['The README explains the limit'],
    });
    if (!created.ok) throw new Error(created.message);
    hidden.add(created.task.number);
    const backlog = await s.taskReads.listBacklog();

    expect(backlog.items.map((item) => item.ref)).toContain(created.task.ref);
    expect(await s.fake.listOpenIssues(API.path)).not.toContainEqual(
      expect.objectContaining({ number: created.task.number }),
    );
    expect(s.bundleCalls).toContain('backlog');
  });

  it.each([
    ['its issues alone', false, 'milestoneIssues'],
    ['a sprint board bundle', true, 'sprintBoard'],
  ] as const)(
    'show on the Kanban a task KanbAI just added to the sprint, read by %s',
    async (_name, withoutMilestoneIssues, bundle) => {
      const s = await services({ withoutMilestoneIssues });
      listsLate(s.fake, new Set([4]));
      const ref = { repo: API, number: 4 };

      const added = await s.sprints.addToActiveSprint(ref);
      if (!added.ok) throw new Error(added.message);
      const board = await s.sprints.sprintBoard();

      expect(board.ok && board.tasks.map((task) => task.ref)).toContain('acme/api#4');
      expect(await s.fake.listIssuesByMilestone(API.path, 'Sprint 2')).not.toContainEqual(
        expect.objectContaining({ number: 4 }),
      );
      expect(s.bundleCalls).toContain(bundle);
      expect(s.calls.get('listIssuesByMilestone') ?? 0).toBe(0);
    },
  );
});

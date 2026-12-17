/*
 * What the bench scripts share: the services they measure and the calls each task screen makes
 * when it opens (see packages/web/src/views). Run `pnpm build` first: they load the built packages.
 *
 * Real mode reads the forges of the user's configuration, as `kanbai serve` does, with the token
 * of `gh` read once (outside the timing). Opening a screen may write the `ready` label there, as
 * the app does. Fake mode reads the fake forge of a seed (by default the basic seed of the
 * tests), where every forge call waits `latency` ms first, as a round trip to a forge would: it
 * needs no network and writes nothing outside the process.
 */
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import {
  createFakeForge,
  createKanbaiServices,
  emptyUserConfig,
  loadFakeForgeSeed,
} from '../../packages/core/dist/index.js';
import { createServices } from '../../packages/forges/dist/index.js';

const BASIC_SEED = fileURLToPath(
  new URL('../../packages/core/test/fixtures/basic-seed.json', import.meta.url),
);

/**
 * The calls each screen makes when it opens, given the task the task detail shows. Left out: the
 * current user the task detail also asks for (`GET /api/me`), one request per forge host that runs
 * alongside these and that this work does not change.
 */
export const screens = {
  backlog: (s) => Promise.all([s.taskReads.listBacklog(), s.repositories.listCached()]),
  kanban: (s) => Promise.all([s.sprints.sprintBoard(), s.repositories.listCached()]),
  // The task detail finds its repository in the configuration (`GET /api/repos/followed`, no
  // forge read), then makes these calls together.
  task: (s, ref) =>
    Promise.all([s.repositories.listCached(), s.taskReads.getTask(ref), s.sprints.taskSprint(ref)]),
};

/**
 * A function that builds fresh services (cold caches) on each call, every forge request going
 * through `onRequest(describe)` first, where `describe()` names the request.
 */
export async function servicesFactory({ fake, latency = 250, onRequest = () => undefined }) {
  if (fake === undefined) {
    process.env.KANBAI_TOKEN_GITHUB_COM ??= execFileSync('gh', ['auth', 'token'], {
      encoding: 'utf8',
    }).trim();
    const fetch = (input, init) => {
      onRequest(() => describeFetch(input, init));
      return globalThis.fetch(input, init);
    };
    return () => createServices({ forge: 'real', fetch });
  }
  const seed = await loadFakeForgeSeed(fake === true ? BASIC_SEED : fake);
  const forge = slowed(createFakeForge(seed), latency, onRequest);
  const repos = (seed.repos ?? []).map((repo) => ({
    forge: seed.forge ?? 'github',
    host: seed.host ?? 'github.com',
    path: repo.path,
  }));
  const config = { ...emptyUserConfig(), repos };
  const store = { read: () => Promise.resolve(config), write: () => Promise.resolve() };
  return () => createKanbaiServices({ config: store, forgeProvider: () => forge });
}

/**
 * The task the task detail opens: the first of the active sprint, else the first of the backlog.
 * Undefined when there is none.
 */
export async function pickTask(services) {
  const board = await services.sprints.sprintBoard();
  const backlog = await services.taskReads.listBacklog();
  const sprintTasks = board.ok ? board.tasks : [];
  const item = sprintTasks[0] ?? backlog.items[0];
  return {
    backlogTasks: backlog.items.length,
    sprintTasks: sprintTasks.length,
    task:
      item === undefined
        ? undefined
        : { label: item.ref, ref: { repo: item.repo, number: item.number } },
  };
}

/** The forge `forge`, each of its calls waiting `latency` ms first. */
function slowed(forge, latency, onRequest) {
  return new Proxy(forge, {
    get(target, property, receiver) {
      const value = Reflect.get(target, property, receiver);
      if (typeof value !== 'function') return value;
      return async (...args) => {
        onRequest(
          () => `${String(property)}(${args.filter((a) => typeof a !== 'object').join(', ')})`,
        );
        await new Promise((resolve) => setTimeout(resolve, latency));
        return value.apply(target, args);
      };
    },
  });
}

function describeFetch(input, init) {
  const url = String(input).replace('https://api.github.com', '');
  const body = String(init?.body ?? '');
  const query = body.includes('query')
    ? ` ${(/query\s+(\w+)/.exec(body) ?? ['', 'graphql'])[1]}`
    : '';
  return `${init?.method ?? 'GET'} ${url}${query}`;
}

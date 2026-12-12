/*
 * Network-free benchmark harness for issue #234 (second optimization pass). Every timed load is
 * checked complete (every repository, task, comment and sprint, no warning) before it counts.
 *
 * Exercises the real `@kanbai/forges` GitHub and GitLab Free adapters and `@kanbai/core` services
 * against in-memory mocked HTTP servers (`mock-forges.js`) with realistic simulated network
 * latency, jitter, and per-host concurrency. Never touches the network.
 *
 * Usage (after `pnpm build`):
 *   node scripts/bench/eval-bench.js --label baseline [--runs 9] [--out scripts/bench/results/v2-baseline.json] [--trace]
 *     [--scenarios backlog,kanban,task,cli,taskWeb,warmNav]
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { parseArgs } from 'node:util';
import { emptyUserConfig } from '../../packages/core/dist/index.js';
import { createServices } from '../../packages/forges/dist/index.js';
import { median } from './median.js';
import {
  buildBenchmarkWorld,
  createMockGitHubHandler,
  createMockGitLabHandler,
  withNetworkSimulation,
} from './mock-forges.js';

const { values } = parseArgs({
  options: {
    runs: { type: 'string', default: '9' },
    label: { type: 'string', default: 'run' },
    out: { type: 'string' },
    forge: { type: 'string', default: 'both' }, // github | gitlab | both
    'web-mode': { type: 'string', default: 'legacy' }, // legacy | optimized
    trace: { type: 'boolean', default: false },
    rtt: { type: 'string', default: '135' },
    concurrency: { type: 'string', default: '8' },
    // Comma-separated scenario names; default: every scenario.
    scenarios: { type: 'string' },
  },
});

// No run would leave nothing to check and write medians of nothing.
if (!/^0*[1-9]\d*$/.test(values.runs)) {
  console.error(`--runs must be a positive integer, not "${values.runs}".`);
  process.exit(1);
}
const runs = Number(values.runs);
const baseRttMs = Number(values.rtt);
const maxConcurrent = Number(values.concurrency);
const webOptimized = values['web-mode'] === 'optimized';

function percentile(sorted, p) {
  if (sorted.length === 0) return 0;
  const idx = (sorted.length - 1) * p;
  const lo = Math.floor(idx);
  const hi = Math.ceil(idx);
  if (lo === hi) return sorted[lo];
  return Math.round(sorted[lo] + (sorted[hi] - sorted[lo]) * (idx - lo));
}

function stats(rows) {
  const times = rows.map((r) => r.ms).sort((a, b) => a - b);
  const reqs = rows.map((r) => r.requests).sort((a, b) => a - b);
  const restReqs = rows.map((r) => r.restRequests).sort((a, b) => a - b);
  const gqlReqs = rows.map((r) => r.graphqlRequests).sort((a, b) => a - b);
  return {
    medianMs: median(times),
    minMs: times[0] ?? 0,
    maxMs: times.at(-1) ?? 0,
    p25Ms: percentile(times, 0.25),
    p75Ms: percentile(times, 0.75),
    iqrMs: percentile(times, 0.75) - percentile(times, 0.25),
    requests: median(reqs),
    restRequests: median(restReqs),
    graphqlRequests: median(gqlReqs),
  };
}

/**
 * Runs the 4 screen scenarios + warm cross-screen navigation for one forge kind.
 */
async function benchmarkForge(forgeKind) {
  const host = forgeKind === 'github' ? 'github.com' : 'gitlab.com';
  const world = buildBenchmarkWorld();
  const repos = world.repos.map((r) => ({ forge: forgeKind, host, path: r.path }));
  const config = { ...emptyUserConfig(), repos };
  const store = { read: () => Promise.resolve(config), write: () => Promise.resolve() };
  const tokenProvider = {
    getToken: () => Promise.resolve('bench-token'),
    clearCache: () => undefined,
  };
  const targetRef = { repo: repos[0], number: 2 };

  const handler =
    forgeKind === 'github' ? createMockGitHubHandler(world) : createMockGitLabHandler(world);

  const freshServices = async (seed, onRequest) => {
    const fetch = withNetworkSimulation(handler, {
      baseRttMs,
      maxConcurrent,
      seed,
      onRequest,
    });
    return createServices({ forge: 'real', config: store, tokenProvider, fetch });
  };

  /**
   * Lists repositories the way the task screens do: after S2 (`listCached` / cached route), task
   * screens reuse cached rules instead of forcing a full re-read of every repo on mount.
   */
  const screenRepos = (s) =>
    webOptimized && typeof s.repositories.listCached === 'function'
      ? s.repositories.listCached()
      : s.repositories.list();

  // Each scenario returns what its screen shows; `check` refuses a load that is not complete.
  const backlogScreen = (s) =>
    Promise.all([s.taskReads.listBacklog(), screenRepos(s), s.sprints.listSprints()]);
  const kanbanScreen = (s) => Promise.all([s.sprints.sprintBoard(), screenRepos(s)]);
  const taskScreen = (s) =>
    Promise.all([s.taskReads.getTask(targetRef), s.sprints.taskSprint(targetRef), screenRepos(s)]);

  const scenarios = {
    // BacklogView: GET /api/backlog + GET /api/repos + GET /api/sprints
    backlog: async (s) => ({ backlog: await backlogScreen(s) }),
    // KanbanView: GET /api/sprints/active + GET /api/repos
    kanban: async (s) => ({ kanban: await kanbanScreen(s) }),
    // Task detail, service level: the task, its sprint and the repositories in parallel, as the
    // task page reads them (without `/api/me`).
    task: async (s) => ({ task: await taskScreen(s) }),
    // CLI `kanbai get <ref>`: resolves the reference against the configuration, then reads the
    // task alone (`packages/cli/src/task-read-commands.ts`).
    cli: async (s) => {
      await s.config.read();
      return { cli: await s.taskReads.getTask(targetRef) };
    },
    // TaskDetailView in the browser. Legacy: waits for /api/repos and /api/me, then reads the task
    // and its sprint. Optimized: resolves the repository from the local configuration (no forge
    // call), then reads task, sprint, cached repositories and /api/me (the current user, which the
    // page needs to offer "assign to me") at the same time.
    taskWeb: async (s) => {
      const me = () => s.forgeProvider(forgeKind, host).getCurrentUser();
      if (!webOptimized) {
        const [repos, user] = await Promise.all([s.repositories.list(), me()]);
        const [task, sprint] = await Promise.all([
          s.taskReads.getTask(targetRef),
          s.sprints.taskSprint(targetRef),
        ]);
        return { task: [task, sprint, repos], user };
      }
      await s.config.read();
      const [task, user] = await Promise.all([taskScreen(s), me()]);
      return { task, user };
    },
    // Warm navigation: Backlog, then Kanban, then a task page without Refresh; only the Kanban
    // and task page loads are measured.
    warmNav: async (s, resetCounter) => {
      const backlog = await backlogScreen(s);
      resetCounter();
      const kanban = await kanbanScreen(s);
      const task = await taskScreen(s);
      return { backlog, kanban, task };
    },
  };

  /** Throws unless every screen of `shown` is complete: no refusal, no warning, every task. */
  const check = (name, shown) => {
    const fail = (why) => {
      throw new Error(`[${forgeKind}] ${name}: incomplete load, ${why}`);
    };
    const reposOk = (repos) => {
      if (repos.length !== 4 || repos.some((r) => r.rules.status !== 'ok')) {
        fail(`repositories ${JSON.stringify(repos.map((r) => r.rules.status))}`);
      }
    };
    if (shown.backlog !== undefined) {
      const [backlog, repos, sprints] = shown.backlog;
      if (backlog.items.length !== 35 || backlog.warnings.length > 0) {
        fail(`backlog ${backlog.items.length} items, ${JSON.stringify(backlog.warnings)}`);
      }
      reposOk(repos);
      if (sprints.repoWarnings.length > 0 || sprints.sprints[0]?.number !== 4) {
        fail(`sprints ${JSON.stringify(sprints.repoWarnings)}`);
      }
    }
    if (shown.kanban !== undefined) {
      const [board, repos] = shown.kanban;
      if (!board.ok || board.sprint?.number !== 4 || board.tasks.length !== 17) {
        fail(`kanban ${board.ok ? `${board.sprint?.number}/${board.tasks.length}` : board.code}`);
      }
      if (board.warnings.length > 0) fail(`kanban warnings ${JSON.stringify(board.warnings)}`);
      reposOk(repos);
    }
    const taskOk = (task) => {
      if (!task.ok || task.warnings.length > 0) fail(`task ${JSON.stringify(task)}`);
      if (task.task.comments.length !== 2 || task.task.linkedChangeRequests.length !== 2) {
        fail(
          `task comments ${task.task.comments.length}, PRs ${task.task.linkedChangeRequests.length}`,
        );
      }
    };
    if (shown.cli !== undefined) taskOk(shown.cli);
    if (shown.task !== undefined) {
      const [task, sprint, repos] = shown.task;
      taskOk(task);
      if (!sprint.ok || sprint.warnings.length > 0 || sprint.activeSprint?.number !== 4) {
        fail(`task sprint ${JSON.stringify(sprint)}`);
      }
      reposOk(repos);
    }
    if (name === 'taskWeb' && shown.user?.login !== world.currentUser.login) {
      fail(`current user ${JSON.stringify(shown.user)}`);
    }
  };

  const results = [];
  const traces = {};
  const chosen =
    values.scenarios === undefined
      ? Object.entries(scenarios)
      : values.scenarios.split(',').map((name) => {
          const fn = scenarios[name.trim()];
          if (fn === undefined) throw new Error(`Unknown scenario ${name}.`);
          return [name.trim(), fn];
        });

  for (let run = 0; run < runs; run += 1) {
    for (const [name, fn] of chosen) {
      let requests = 0;
      let restRequests = 0;
      let graphqlRequests = 0;
      let t0 = 0;
      const log = [];
      let counting = true;
      const services = await freshServices(1000 + run * 31 + name.length * 7, (info) => {
        if (!counting) return;
        requests += 1;
        if (info.kind === 'graphql') graphqlRequests += 1;
        else restRequests += 1;
        if (values.trace && run === 0) {
          log.push({ t: Math.round(performance.now() - t0), label: info.label });
        }
      });

      const resetCounter = () => {
        requests = 0;
        restRequests = 0;
        graphqlRequests = 0;
        log.length = 0;
        t0 = performance.now();
      };

      let shown;
      if (name === 'warmNav') {
        counting = false;
        t0 = performance.now();
        shown = await fn(services, () => {
          counting = true;
          resetCounter();
        });
      } else {
        t0 = performance.now();
        shown = await fn(services, resetCounter);
      }
      const ms = Math.round(performance.now() - t0);
      // A time counts only for a complete load.
      check(name, shown);
      results.push({ run, name, ms, requests, restRequests, graphqlRequests });
      if (values.trace && run === 0) {
        traces[name] = { ms, requests, events: log };
      }
    }
  }

  const summary = Object.fromEntries(
    chosen.map(([name]) => [name, stats(results.filter((r) => r.name === name))]),
  );

  return { forge: forgeKind, summary, results, ...(values.trace ? { traces } : {}) };
}

const forgesToRun = values.forge === 'both' ? ['github', 'gitlab'] : [values.forge];
const report = {
  label: values.label,
  date: new Date().toISOString(),
  runs,
  config: { baseRttMs, maxConcurrent, webOptimized, repos: 4, backlogTasks: 35, sprintTasks: 17 },
  forges: {},
};

for (const forgeKind of forgesToRun) {
  const res = await benchmarkForge(forgeKind);
  report.forges[forgeKind] = res;
  console.error(`\n=== ${values.label} [${forgeKind}] (median of ${runs} runs) ===`);
  for (const [name, s] of Object.entries(res.summary)) {
    console.error(
      `  ${name.padEnd(10)} ${String(s.medianMs).padStart(5)} ms  [min ${s.minMs}, max ${s.maxMs}, IQR ${s.iqrMs}]  |  ${String(s.requests).padStart(2)} reqs (${s.restRequests} REST, ${s.graphqlRequests} GQL)`,
    );
  }
  if (values.trace && res.traces) {
    for (const [name, tr] of Object.entries(res.traces)) {
      console.error(`  -- trace ${name} (${tr.ms} ms, ${tr.requests} reqs) --`);
      for (const ev of tr.events) {
        console.error(`    ${String(ev.t).padStart(5)} ms  ${ev.label}`);
      }
    }
  }
}

console.log(JSON.stringify(report.forges, null, 2));
if (values.out !== undefined) {
  mkdirSync(dirname(values.out), { recursive: true });
  writeFileSync(values.out, `${JSON.stringify(report, null, 2)}\n`);
}

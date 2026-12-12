/*
 * Network-free benchmark harness for issue #234 (second optimization pass).
 *
 * Exercises the real `@kanbai/forges` GitHub and GitLab Free adapters and `@kanbai/core` services
 * against in-memory mocked HTTP servers (`mock-forges.js`) with realistic simulated network
 * latency, jitter, and per-host concurrency. Never touches the network.
 *
 * Usage (after `pnpm build`):
 *   node scripts/bench/eval-bench.js --label baseline [--runs 9] [--out scripts/bench/results/v2-baseline.json] [--trace]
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
  },
});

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

  const scenarios = {
    // BacklogView: GET /api/backlog + GET /api/repos + GET /api/sprints
    backlog: (s) =>
      Promise.all([s.taskReads.listBacklog(), screenRepos(s), s.sprints.listSprints()]),
    // KanbanView: GET /api/sprints/active + GET /api/repos
    kanban: (s) => Promise.all([s.sprints.sprintBoard(), screenRepos(s)]),
    // Task detail (service-level parallel, matching scripts/bench/screens.js)
    task: (s) =>
      Promise.all([
        screenRepos(s),
        s.taskReads.getTask(targetRef),
        s.sprints.taskSprint(targetRef),
      ]),
    // TaskDetailView (real browser flow: legacy waits for /api/repos + /api/me first; optimized
    // resolves repo from local config with 0 forge calls and fetches task + sprint in parallel!)
    taskWeb: async (s) => {
      if (!webOptimized) {
        await Promise.all([
          s.repositories.list(),
          s.forgeProvider(forgeKind, host).getCurrentUser(),
        ]);
        await Promise.all([s.taskReads.getTask(targetRef), s.sprints.taskSprint(targetRef)]);
        return;
      }
      // Optimized TaskDetailView: resolves repo from local config (0 forge calls), reuses App.vue's
      // `/api/me`, and starts getTask + taskSprint + cached repo rules in parallel at t=0.
      await s.config.read();
      await Promise.all([
        s.taskReads.getTask(targetRef),
        s.sprints.taskSprint(targetRef),
        screenRepos(s),
      ]);
    },
    // Warm navigation: user opens Backlog, then switches to Kanban, then opens a Task detail
    // without hitting Refresh (measures ONLY the 2nd + 3rd screen switches on warm cache!).
    warmNav: async (s, resetCounter) => {
      await Promise.all([s.taskReads.listBacklog(), screenRepos(s), s.sprints.listSprints()]);
      resetCounter();
      await Promise.all([s.sprints.sprintBoard(), screenRepos(s)]);
      await Promise.all([
        s.taskReads.getTask(targetRef),
        s.sprints.taskSprint(targetRef),
        screenRepos(s),
      ]);
    },
  };

  const results = [];
  const traces = {};

  for (let run = 0; run < runs; run += 1) {
    for (const [name, fn] of Object.entries(scenarios)) {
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

      if (name === 'warmNav') {
        counting = false;
        t0 = performance.now();
        await fn(services, () => {
          counting = true;
          resetCounter();
        });
      } else {
        t0 = performance.now();
        await fn(services, resetCounter);
      }
      const ms = Math.round(performance.now() - t0);
      results.push({ run, name, ms, requests, restRequests, graphqlRequests });
      if (values.trace && run === 0) {
        traces[name] = { ms, requests, events: log };
      }
    }
  }

  const summary = Object.fromEntries(
    Object.keys(scenarios).map((name) => [name, stats(results.filter((r) => r.name === name))]),
  );

  // Sanity-check correctness once per forge (non-timed).
  const check = await freshServices(999, () => undefined);
  const bl = await check.taskReads.listBacklog();
  const kb = await check.sprints.sprintBoard();
  const td = await check.taskReads.getTask(targetRef);
  if (bl.items.length !== 35) {
    throw new Error(`[${forgeKind}] Expected 35 backlog items, got ${bl.items.length}`);
  }
  if (!kb.ok || kb.sprint?.number !== 4 || kb.tasks.length !== 17) {
    throw new Error(
      `[${forgeKind}] Expected Sprint 4 with 17 tasks, got ${kb.ok ? `${kb.sprint?.number}/${kb.tasks.length}` : kb.code}`,
    );
  }
  if (!td.ok || td.task.comments.length !== 2 || td.task.linkedChangeRequests.length !== 2) {
    throw new Error(
      `[${forgeKind}] Task detail sanity check failed: ok=${td.ok}, comments=${td.ok ? td.task.comments.length : 0}, prs=${td.ok ? td.task.linkedChangeRequests.length : 0}`,
    );
  }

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

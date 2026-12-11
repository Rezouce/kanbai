/*
 * Times the forge reads behind the task screens (backlog, Kanban, task detail) with cold caches:
 * fresh services for every run, as after `kanbai serve` starts or after Refresh. Run after
 * `pnpm build`:
 *
 *   node scripts/bench/task-reads.js [--runs 5] [--label baseline] [--out results/x.json]
 *   node scripts/bench/task-reads.js --fake [--seed seed.json] [--latency 250]
 *
 * Without --fake it reads the forges of the user's configuration and needs a `gh` login; opening
 * the screens may write the `ready` label there, as the app does. With --fake it reads the fake
 * forge of a seed, each forge call waiting --latency ms: no network, nothing written outside.
 */
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { parseArgs } from 'node:util';
import { pickTask, screens, servicesFactory } from './screens.js';

const { values } = parseArgs({
  options: {
    runs: { type: 'string', default: '5' },
    label: { type: 'string', default: 'run' },
    out: { type: 'string' },
    fake: { type: 'boolean', default: false },
    seed: { type: 'string' },
    latency: { type: 'string', default: '250' },
  },
});
const runs = Number(values.runs);

let requests = 0;
const fresh = await servicesFactory({
  ...(values.fake ? { fake: values.seed ?? true, latency: Number(values.latency) } : {}),
  onRequest: () => {
    requests += 1;
  },
});

const picked = await pickTask(await fresh());
if (picked.task === undefined) {
  console.error('No task to open: the followed repositories have no open task.');
  process.exit(1);
}
console.error(
  `backlog: ${picked.backlogTasks} tasks, sprint: ${picked.sprintTasks} tasks, task: ${picked.task.label}`,
);

const results = [];
for (let run = 0; run < runs; run += 1) {
  for (const [name, screen] of Object.entries(screens)) {
    const services = await fresh();
    requests = 0;
    const start = performance.now();
    await screen(services, picked.task.ref);
    const result = { name, ms: Math.round(performance.now() - start), requests };
    results.push({ run, ...result });
    console.error(
      `${values.label} run ${run} ${name}: ${result.ms} ms, ${result.requests} requests`,
    );
  }
}

const median = (xs) => {
  const sorted = [...xs].sort((a, b) => a - b);
  const mid = Math.floor(sorted.length / 2);
  return sorted.length % 2 === 1 ? sorted[mid] : Math.round((sorted[mid - 1] + sorted[mid]) / 2);
};
const summary = Object.fromEntries(
  Object.keys(screens).map((name) => {
    const rows = results.filter((r) => r.name === name);
    return [
      name,
      { medianMs: median(rows.map((r) => r.ms)), requests: median(rows.map((r) => r.requests)) },
    ];
  }),
);
const report = {
  label: values.label,
  date: new Date().toISOString(),
  ...(values.fake ? { forge: 'fake', latencyMs: Number(values.latency) } : { forge: 'real' }),
  backlogTasks: picked.backlogTasks,
  sprintTasks: picked.sprintTasks,
  task: picked.task.label,
  summary,
  results,
};
console.log(JSON.stringify(summary, null, 2));
if (values.out !== undefined) {
  mkdirSync(dirname(values.out), { recursive: true });
  writeFileSync(values.out, `${JSON.stringify(report, null, 2)}\n`);
}

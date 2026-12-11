// Times the forge reads behind the task screens (backlog, Kanban, task detail) on the real
// forges of the user's configuration, with cold caches: fresh services for every run, as after
// `kanbai serve` starts or after Refresh. Run after `pnpm build`:
//   node scripts/bench/task-reads.js [--runs 5] [--label baseline] [--out scripts/bench/results/x.json]
// Reads may write the `ready` label, as opening the screens does.
import { execFileSync } from 'node:child_process';
import { mkdirSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { parseArgs } from 'node:util';
import { createServices } from '../../packages/forges/dist/index.js';

const { values } = parseArgs({
  options: {
    runs: { type: 'string', default: '5' },
    label: { type: 'string', default: 'run' },
    out: { type: 'string' },
  },
});
const runs = Number(values.runs);

// One token for every run: `gh auth token` is not what is measured.
process.env.KANBAI_TOKEN_GITHUB_COM ??= execFileSync('gh', ['auth', 'token'], {
  encoding: 'utf8',
}).trim();

let requests = 0;
const countingFetch = (input, init) => {
  requests += 1;
  return fetch(input, init);
};

const fresh = () => createServices({ forge: 'real', fetch: countingFetch });

async function measure(name, screen) {
  const services = await fresh();
  requests = 0;
  const start = performance.now();
  await screen(services);
  return { name, ms: Math.round(performance.now() - start), requests };
}

// The calls each screen makes when it opens (see packages/web/src/views).
const screens = {
  backlog: (s) => Promise.all([s.taskReads.listBacklog(), s.repositories.list()]),
  kanban: (s) => Promise.all([s.sprints.sprintBoard(), s.repositories.list()]),
  task: (s, ref) =>
    Promise.all([s.repositories.list(), s.taskReads.getTask(ref), s.sprints.taskSprint(ref)]),
};

const probe = await fresh();
const board = await probe.sprints.sprintBoard();
const item = board.ok === false ? undefined : board.tasks[0];
const backlog = await probe.taskReads.listBacklog();
const taskRef = (item ?? backlog.items[0]).ref;
const ref = {
  repo: (item ?? backlog.items[0]).repo,
  number: Number(String(taskRef).split('#')[1]),
};
console.error(
  `backlog: ${backlog.items.length} tasks, sprint: ${board.tasks.length} tasks, task: ${taskRef}`,
);

const results = [];
for (let run = 0; run < runs; run += 1) {
  for (const [name, screen] of Object.entries(screens)) {
    const result = await measure(name, (s) => screen(s, ref));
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
  backlogTasks: backlog.items.length,
  sprintTasks: board.tasks.length,
  task: taskRef,
  summary,
  results,
};
console.log(JSON.stringify(summary, null, 2));
if (values.out !== undefined) {
  mkdirSync(dirname(values.out), { recursive: true });
  writeFileSync(values.out, `${JSON.stringify(report, null, 2)}\n`);
}

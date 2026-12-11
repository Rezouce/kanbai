/*
 * Lists the forge requests of one cold load of a task screen, with their start and end times
 * (ms), to see what waits for what. Run after `pnpm build`:
 *
 *   node scripts/bench/trace.js backlog|kanban|task [--fake] [--seed seed.json] [--latency 250]
 *
 * The forges and the modes are those of task-reads.js.
 */
import { parseArgs } from 'node:util';
import { pickTask, screens, servicesFactory } from './screens.js';

const { values, positionals } = parseArgs({
  allowPositionals: true,
  options: {
    fake: { type: 'boolean', default: false },
    seed: { type: 'string' },
    latency: { type: 'string', default: '250' },
  },
});
const screen = screens[positionals[0] ?? ''];
if (screen === undefined) {
  console.error(`Give a screen: ${Object.keys(screens).join(', ')}.`);
  process.exit(2);
}

const log = [];
let t0 = 0;
let tracing = false;
const fresh = await servicesFactory({
  ...(values.fake ? { fake: values.seed ?? true, latency: Number(values.latency) } : {}),
  onRequest: (describe) => {
    if (tracing) log.push({ start: performance.now() - t0, line: describe() });
  },
});
const picked = await pickTask(await fresh());
if (picked.task === undefined) {
  console.error('No task to open: the followed repositories have no open task.');
  process.exit(1);
}
const services = await fresh();
tracing = true;
t0 = performance.now();
await screen(services, picked.task.ref);
const total = performance.now() - t0;
console.log(
  log
    .sort((a, b) => a.start - b.start)
    .map((entry) => `${String(Math.round(entry.start)).padStart(5)}  ${entry.line}`)
    .join('\n'),
);
console.log(`${String(Math.round(total)).padStart(5)}  done, ${log.length} requests`);

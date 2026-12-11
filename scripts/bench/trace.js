// Lists the forge requests of one cold screen load, with their start and end times (ms).
//   node scripts/bench/trace.js backlog|kanban|task
import { execFileSync } from 'node:child_process';
import { createServices } from '../../packages/forges/dist/index.js';

process.env.KANBAI_TOKEN_GITHUB_COM ??= execFileSync('gh', ['auth', 'token'], {
  encoding: 'utf8',
}).trim();
const log = [];
let t0 = 0;
const tracing = async (input, init) => {
  const start = performance.now() - t0;
  const url = String(input).replace('https://api.github.com', '');
  const body = String(init?.body ?? '');
  const query = body.includes('query')
    ? ` ${(/query\s+(\w+)/.exec(body) ?? ['', 'graphql'])[1]}`
    : '';
  const response = await fetch(input, init);
  const end = performance.now() - t0;
  log.push({
    start,
    line: `${String(Math.round(start)).padStart(5)} → ${String(Math.round(end)).padStart(5)}  ${init?.method ?? 'GET'} ${url}${query}`,
  });
  return response;
};
const which = process.argv[2];
const probe = await createServices({ forge: 'real' });
const board = await probe.sprints.sprintBoard();
const item = board.tasks[0];
const ref = { repo: item.repo, number: Number(item.ref.split('#')[1]) };
const s = await createServices({ forge: 'real', fetch: tracing });
t0 = performance.now();
if (which === 'backlog') await Promise.all([s.taskReads.listBacklog(), s.repositories.list()]);
if (which === 'kanban') await Promise.all([s.sprints.sprintBoard(), s.repositories.list()]);
if (which === 'task')
  await Promise.all([s.repositories.list(), s.taskReads.getTask(ref), s.sprints.taskSprint(ref)]);
console.log(
  log
    .sort((a, b) => a.start - b.start)
    .map((l) => l.line)
    .join('\n'),
);

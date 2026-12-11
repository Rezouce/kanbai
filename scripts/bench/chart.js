/*
 * Draws the gains of issue #234 from the results of task-reads.js into results/chart.svg: the
 * load time of each screen on main and on the branch, then after each solution as a share of the
 * baseline, against the 50% goal.
 *
 *   node scripts/bench/chart.js
 */
import { readFileSync, writeFileSync } from 'node:fs';

const results = new URL('results/', import.meta.url);
const read = (name) => JSON.parse(readFileSync(new URL(name, results), 'utf8'));

const SCREENS = [
  ['backlog', 'Backlog', '#2563eb'],
  ['kanban', 'Kanban', '#d97706'],
  ['task', 'Task detail', '#059669'],
];
const STEPS = [
  ['0-baseline.json', '0 main'],
  ['1-labels.json', '1 labels'],
  ['2-prefetch.json', '2 reads early'],
  ['3-redundant.json', '3 milestones'],
  ['4a-concurrency-8.json', '4a ×8'],
  ['4b-concurrency-16.json', '4b ×16'],
];
// The goal of issue #234: load times at 50% of the baseline or less.
const GOAL = 0.5;

const median = (xs) => {
  const sorted = [...xs].sort((a, b) => a - b);
  const mid = Math.floor(sorted.length / 2);
  return sorted.length % 2 === 1 ? sorted[mid] : Math.round((sorted[mid - 1] + sorted[mid]) / 2);
};
const ms = (v) => `${v.toLocaleString('en-US')} ms`;
const text = (x, y, value, attrs = '') =>
  `<text x="${x}" y="${y}" ${attrs}>${String(value).replace(/&/g, '&amp;').replace(/</g, '&lt;')}</text>`;

const final = read('7-final-interleaved-15.json');
const runs = final.main.filter((r) => r.name === 'backlog').length;
const bars = SCREENS.map(([id, name]) => ({
  name,
  main: median(final.main.filter((r) => r.name === id).map((r) => r.ms)),
  branch: median(final.branch.filter((r) => r.name === id).map((r) => r.ms)),
}));
const steps = STEPS.map(([file, label]) => ({ label, summary: read(file).summary }));

const W = 760;
const out = [];
out.push(`<rect width="${W}" height="640" fill="#ffffff"/>`);
out.push(
  text(
    24,
    36,
    'Cold load of the task screens, main against the branch',
    'font-size="18" font-weight="600"',
  ),
);
out.push(
  text(
    24,
    58,
    `Median of ${runs} cold loads each, interleaved, real GitHub API, 4 repositories`,
    'font-size="12" fill="#555"',
  ),
);

// Bars: main and branch per screen.
const left = 120;
const right = W - 150;
const max = Math.max(...bars.map((b) => b.main));
const x = (v) => left + (v / max) * (right - left);
bars.forEach((b, i) => {
  const y = 84 + i * 62;
  out.push(text(24, y + 26, b.name, 'font-size="13"'));
  out.push(
    `<rect x="${left}" y="${y}" width="${x(b.main) - left}" height="20" rx="2" fill="#c7c7c7"/>`,
  );
  out.push(text(x(b.main) + 6, y + 15, `${ms(b.main)} main`, 'font-size="12"'));
  out.push(
    `<rect x="${left}" y="${y + 24}" width="${x(b.branch) - left}" height="20" rx="2" fill="${SCREENS[i][2]}"/>`,
  );
  const cut = Math.round((1 - b.branch / b.main) * 100);
  out.push(
    text(
      x(b.branch) + 6,
      y + 39,
      `${ms(b.branch)} branch, −${cut}%`,
      'font-size="12" font-weight="600"',
    ),
  );
});

// Lines: each step as a share of the baseline.
const top = 300;
out.push(
  text(
    24,
    top,
    'Load time after each solution, as a share of main (median of 7 cold loads per step)',
    'font-size="15" font-weight="600"',
  ),
);
const pl = 64;
const pr = W - 80;
const pt = top + 30;
const pb = 600;
const sx = (i) => pl + (i * (pr - pl)) / (steps.length - 1);
const sy = (share) => pb - (share / 1.05) * (pb - pt);
for (const tick of [0, 0.25, 0.5, 0.75, 1]) {
  out.push(`<line x1="${pl}" x2="${pr}" y1="${sy(tick)}" y2="${sy(tick)}" stroke="#e5e5e5"/>`);
  out.push(
    text(pl - 8, sy(tick) + 4, `${tick * 100}%`, 'font-size="11" fill="#555" text-anchor="end"'),
  );
}
out.push(
  `<line x1="${pl}" x2="${pr}" y1="${sy(GOAL)}" y2="${sy(GOAL)}" stroke="#dc2626" stroke-dasharray="5 4" stroke-width="1.5"/>`,
);
out.push(text(pl + 4, sy(GOAL) - 5, '50% goal', 'font-size="11" fill="#dc2626"'));
steps.forEach((step, i) =>
  out.push(text(sx(i), pb + 20, step.label, 'font-size="11" fill="#555" text-anchor="middle"')),
);
SCREENS.forEach(([id, name, color], s) => {
  const base = steps[0].summary[id].medianMs;
  const points = steps.map((step, i) => [sx(i), sy(step.summary[id].medianMs / base)]);
  out.push(
    `<polyline fill="none" stroke="${color}" stroke-width="2" points="${points.map((p) => p.join(',')).join(' ')}"/>`,
  );
  for (const [px, py] of points)
    out.push(`<circle cx="${px}" cy="${py}" r="3.5" fill="${color}"/>`);
  const last = steps.at(-1).summary[id].medianMs / base;
  out.push(
    text(
      pr + 6,
      points.at(-1)[1] + 4 + (s - 1) * 12,
      `${name} ${Math.round(last * 100)}%`,
      `font-size="11" fill="${color}"`,
    ),
  );
});

const svg = `<svg xmlns="http://www.w3.org/2000/svg" width="${W}" height="640" viewBox="0 0 ${W} 640" font-family="system-ui, sans-serif" role="img" aria-label="Cold load times of the task screens on main and on the branch, and after each solution">\n${out.join('\n')}\n</svg>\n`;
writeFileSync(new URL('chart.svg', results), svg);
console.log(`Wrote ${new URL('chart.svg', results).pathname}`);

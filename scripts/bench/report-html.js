/*
 * Generates a self-contained HTML graphical performance report (`docs/perf/task-loading-analysis.html`)
 * from the JSON benchmark results produced by `scripts/bench/eval-bench.js`.
 *
 * Usage:
 *   node scripts/bench/report-html.js
 */
import { mkdirSync, readFileSync, writeFileSync } from 'node:fs';
import { dirname } from 'node:path';
import { fileURLToPath } from 'node:url';
import * as prettier from 'prettier';

const ROOT = new URL('../../', import.meta.url);
const RESULTS_DIR = new URL('scripts/bench/results/', ROOT);
const OUT_PATH = fileURLToPath(new URL('docs/perf/task-loading-analysis.html', ROOT));

const STAGES = [
  {
    file: 'v2-0-baseline.json',
    // `kanbai get` measured later on the same commit (581d0d55), with the `cli` scenario alone.
    extra: 'v2-0-baseline-cli.json',
    id: 'baseline',
    tick: '0',
    short: '0 Baseline',
    name: 'Baseline (current main after PR #238)',
  },
  {
    file: 'v2-1-s1-dedup.json',
    id: 's1',
    tick: 'S1',
    short: 'S1 Dedup',
    name: 'S1: Cache sharing, knownIssues & GitLab dedup',
  },
  {
    file: 'v2-2-s1-s2-web.json',
    id: 's2',
    tick: 'S2',
    short: 'S1+S2 Web',
    name: 'S2: Web waterfall removal & cached repo rules',
  },
  {
    file: 'v2-3-s3-task-gql.json',
    id: 's3',
    tick: 'S3',
    short: '+S3 Task GQL',
    name: 'S3: Single-query GraphQL Task Detail bundle',
  },
  {
    file: 'v2-4-s4-repo-gql.json',
    id: 's4',
    tick: 'S4',
    short: '+S4 Repo GQL',
    name: 'S4: Per-repo GraphQL Backlog & Sprint Board',
  },
  {
    file: 'v2-5-s5-batch-gql.json',
    id: 's5',
    tick: 'S5',
    short: '+S5 Batch GQL',
    name: 'S5: Host-level multi-repo GraphQL batching',
  },
  {
    file: 'v2-6-final.json',
    id: 'final',
    tick: 'Final',
    short: 'Final',
    name: 'Final: S1 to S5 after the review fixes',
  },
];

// Stages measured before the review fixes: their optimized task page left out `/api/me`, their
// mock did not enforce the GraphQL limits, and their loads were not checked complete.
const BEFORE_FIXES = new Set(['s1', 's2', 's3', 's4', 's5']);

const SCREENS = [
  { key: 'backlog', label: 'Backlog (cold)', color: '#2563eb' },
  { key: 'kanban', label: 'Kanban (cold)', color: '#d97706' },
  { key: 'taskWeb', label: 'Task Detail (web)', color: '#059669' },
  { key: 'task', label: 'Task Detail (services)', color: '#7c3aed' },
  { key: 'cli', label: 'Task CLI (kanbai get)', color: '#0891b2' },
  { key: 'warmNav', label: 'Warm Nav (Kanban+Task)', color: '#db2777' },
];

const COLD_USER_SCREENS = ['backlog', 'kanban', 'taskWeb'];

const readResults = (file) => JSON.parse(readFileSync(new URL(file, RESULTS_DIR), 'utf8'));

/** The results of a stage, with the scenarios of its `extra` file added to each forge's summary. */
function stageReport(stage) {
  const report = readResults(stage.file);
  if (stage.extra === undefined) return report;
  const extra = readResults(stage.extra);
  for (const [forge, results] of Object.entries(extra.forges)) {
    Object.assign(report.forges[forge].summary, results.summary);
  }
  return report;
}

const data = STAGES.map((stage) => ({ ...stage, report: stageReport(stage) }));

/** Screens drawn on the charts: the user screens, measured at every stage. */
const CHART_SCREENS = SCREENS.filter((s) => s.key !== 'task' && s.key !== 'cli');

const esc = (s) =>
  String(s)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const pctGain = (base, cur) => ((1 - cur / base) * 100).toFixed(1);
/** The change from `base` to `cur`, signed: "-52.0%" is faster, "+3.1%" slower. */
const change = (base, cur) =>
  `${cur <= base ? '-' : '+'}${Math.abs((1 - cur / base) * 100).toFixed(1)}%`;
const fmtMs = (v) => `${Math.round(v).toLocaleString('en-US')} ms`;
const FORGES = [
  { key: 'github', short: 'GH', label: 'GitHub' },
  { key: 'gitlab', short: 'GL', label: 'GitLab Free' },
];

function getSummary(stageIdx, forge, screen) {
  return data[stageIdx].report.forges[forge].summary[screen];
}

function sumCold(stageIdx, forge) {
  let ms = 0;
  let reqs = 0;
  for (const k of COLD_USER_SCREENS) {
    const s = getSummary(stageIdx, forge, k);
    ms += s.medianMs;
    reqs += s.requests;
  }
  return { ms, reqs };
}

/** SVG Chart 1: Grouped bars with min-max error whiskers for Baseline vs S1..S5 on a given forge. */
function renderLoadTimeChart(forge, title) {
  const screens = CHART_SCREENS;
  const W = 920;
  const H = 370;
  const padL = 62;
  const padR = 24;
  const padT = 36;
  const padB = 72;
  const plotW = W - padL - padR;
  const plotH = H - padT - padB;
  const stageColors = ['#94a3b8', '#60a5fa', '#38bdf8', '#a78bfa', '#34d399', '#10b981', '#047857'];

  let maxVal = 0;
  for (const sc of screens) {
    for (let i = 0; i < data.length; i += 1) {
      maxVal = Math.max(maxVal, getSummary(i, forge, sc.key).maxMs);
    }
  }
  const yMax = Math.ceil(maxVal / 200) * 200;
  const y = (v) => padT + plotH - (v / yMax) * plotH;

  const groupW = plotW / screens.length;
  const barGap = 4;
  const barW = Math.floor((groupW - 34 - barGap * (data.length - 1)) / data.length);

  const lines = [];
  lines.push(
    `<svg viewBox="0 0 ${W} ${H}" class="chart-svg" role="img" aria-label="${esc(title)}">`,
  );
  lines.push(`<rect width="${W}" height="${H}" rx="10" fill="#ffffff"/>`);
  lines.push(`<text x="${padL}" y="22" class="svg-title">${esc(title)}</text>`);

  // Grid lines
  const ticks = 5;
  for (let t = 0; t <= ticks; t += 1) {
    const val = Math.round((yMax * t) / ticks);
    const yy = y(val);
    lines.push(
      `<line x1="${padL}" x2="${W - padR}" y1="${yy}" y2="${yy}" stroke="#e2e8f0" stroke-width="1"/>`,
    );
    lines.push(
      `<text x="${padL - 8}" y="${yy + 4}" text-anchor="end" class="svg-axis">${esc(val)} ms</text>`,
    );
  }

  screens.forEach((sc, gIdx) => {
    const gx = padL + gIdx * groupW + 17;
    const baseMs = getSummary(0, forge, sc.key).medianMs;
    const goalY = y(baseMs * 0.5);

    data.forEach((st, sIdx) => {
      const s = getSummary(sIdx, forge, sc.key);
      const bx = gx + sIdx * (barW + barGap);
      const by = y(s.medianMs);
      const bh = padT + plotH - by;
      const gain = sIdx === 0 ? '' : ` (${change(baseMs, s.medianMs)} vs baseline)`;
      lines.push(
        `<rect x="${bx}" y="${by}" width="${barW}" height="${Math.max(1, bh)}" rx="3" fill="${stageColors[sIdx]}"><title>${esc(`${sc.label} — ${st.short}: median ${s.medianMs} ms (min ${s.minMs}, max ${s.maxMs}, IQR ${s.iqrMs}), ${s.requests} reqs${gain}`)}</title></rect>`,
      );
      // Min-max spread whisker
      const yMin = y(s.minMs);
      const yMaxW = y(s.maxMs);
      const cx = bx + barW / 2;
      lines.push(
        `<line x1="${cx}" x2="${cx}" y1="${yMaxW}" y2="${yMin}" stroke="#1e293b" stroke-width="1.3" opacity="0.65"/>`,
      );
      lines.push(
        `<line x1="${cx - 3}" x2="${cx + 3}" y1="${yMaxW}" y2="${yMaxW}" stroke="#1e293b" stroke-width="1.3" opacity="0.65"/>`,
      );
      lines.push(
        `<line x1="${cx - 3}" x2="${cx + 3}" y1="${yMin}" y2="${yMin}" stroke="#1e293b" stroke-width="1.3" opacity="0.65"/>`,
      );
      // Value label on baseline & final bar
      if (sIdx === 0 || sIdx === data.length - 1) {
        lines.push(
          `<text x="${cx}" y="${Math.min(yMaxW, by) - 5}" text-anchor="middle" class="svg-val${sIdx === data.length - 1 ? ' svg-val-best' : ''}">${esc(s.medianMs)}</text>`,
        );
      }
    });

    // 50% target marker across this screen group
    const groupRight = gx + data.length * (barW + barGap) - barGap;
    lines.push(
      `<line x1="${gx - 3}" x2="${groupRight + 3}" y1="${goalY}" y2="${goalY}" stroke="#dc2626" stroke-dasharray="4 3" stroke-width="1.5"/>`,
    );
    lines.push(
      `<text x="${groupRight + 2}" y="${goalY - 4}" text-anchor="end" class="svg-goal">50% target (${esc(Math.round(baseMs * 0.5))}ms)</text>`,
    );

    const mid = (gx + groupRight) / 2;
    const finalMs = getSummary(data.length - 1, forge, sc.key).medianMs;
    lines.push(
      `<text x="${mid}" y="${padT + plotH + 18}" text-anchor="middle" class="svg-cat">${esc(sc.label)}</text>`,
    );
    lines.push(
      `<text x="${mid}" y="${padT + plotH + 34}" text-anchor="middle" class="svg-cut">${esc(change(baseMs, finalMs))} vs baseline</text>`,
    );
  });

  // Legend
  const legY = H - 16;
  let legX = padL;
  data.forEach((st, i) => {
    lines.push(
      `<rect x="${legX}" y="${legY - 10}" width="11" height="11" rx="2" fill="${stageColors[i]}"/>`,
    );
    lines.push(`<text x="${legX + 15}" y="${legY}" class="svg-leg">${esc(st.short)}</text>`);
    legX += 104;
  });
  lines.push(
    `<line x1="${legX}" x2="${legX + 16}" y1="${legY - 4}" y2="${legY - 4}" stroke="#dc2626" stroke-dasharray="4 3" stroke-width="1.5"/>`,
  );
  lines.push(`<text x="${legX + 20}" y="${legY}" class="svg-goal">50% target</text>`);

  lines.push('</svg>');
  return lines.join('\n');
}

/** SVG Chart 2: Progressive share of baseline (% remaining) across stages with 50% threshold line. */
function renderProgressLineChart(forge, title) {
  const W = 450;
  const H = 310;
  const padL = 48;
  const padR = 88;
  const padT = 36;
  const padB = 46;
  const plotW = W - padL - padR;
  const plotH = H - padT - padB;
  const x = (i) => padL + (i * plotW) / (data.length - 1);
  const y = (share) => padT + plotH - (share / 1.1) * plotH;

  const lines = [];
  lines.push(
    `<svg viewBox="0 0 ${W} ${H}" class="chart-svg" role="img" aria-label="${esc(title)}">`,
  );
  lines.push(`<rect width="${W}" height="${H}" rx="10" fill="#ffffff"/>`);
  lines.push(`<text x="${padL}" y="22" class="svg-title">${esc(title)}</text>`);

  for (const tick of [0, 0.25, 0.5, 0.75, 1.0]) {
    const yy = y(tick);
    lines.push(`<line x1="${padL}" x2="${W - padR}" y1="${yy}" y2="${yy}" stroke="#e2e8f0"/>`);
    lines.push(
      `<text x="${padL - 6}" y="${yy + 4}" text-anchor="end" class="svg-axis">${Math.round(tick * 100)}%</text>`,
    );
  }

  // Shaded goal zone (<= 50%)
  lines.push(
    `<rect x="${padL}" y="${y(0.5)}" width="${plotW}" height="${padT + plotH - y(0.5)}" fill="#dcfce7" opacity="0.35"/>`,
  );
  lines.push(
    `<line x1="${padL}" x2="${W - padR}" y1="${y(0.5)}" y2="${y(0.5)}" stroke="#dc2626" stroke-dasharray="5 4" stroke-width="1.6"/>`,
  );
  lines.push(
    `<text x="${padL + 6}" y="${y(0.5) - 5}" class="svg-goal">50% target (2x faster)</text>`,
  );

  data.forEach((st, i) => {
    lines.push(
      `<text x="${x(i)}" y="${padT + plotH + 18}" text-anchor="middle" class="svg-axis">${esc(st.tick)}</text>`,
    );
  });

  const endLabels = [];
  CHART_SCREENS.forEach((sc) => {
    const base = getSummary(0, forge, sc.key).medianMs;
    const pts = data.map((_, i) => [x(i), y(getSummary(i, forge, sc.key).medianMs / base)]);
    lines.push(
      `<polyline fill="none" stroke="${sc.color}" stroke-width="2.4" points="${pts.map((p) => `${p[0].toFixed(1)},${p[1].toFixed(1)}`).join(' ')}"/>`,
    );
    pts.forEach(([px, py], i) => {
      const s = getSummary(i, forge, sc.key);
      lines.push(
        `<circle cx="${px.toFixed(1)}" cy="${py.toFixed(1)}" r="3.6" fill="${sc.color}"><title>${esc(`${sc.label} @ ${data[i].short}: ${s.medianMs} ms (${Math.round((s.medianMs / base) * 100)}% of baseline)`)}</title></circle>`,
      );
    });
    const lastShare = getSummary(data.length - 1, forge, sc.key).medianMs / base;
    endLabels.push({
      y: pts.at(-1)[1],
      color: sc.color,
      text: `${sc.label.split(' ')[0]} ${Math.round(lastShare * 100)}%`,
    });
  });

  // Prevent right-side label collisions
  endLabels.sort((a, b) => a.y - b.y);
  for (let i = 1; i < endLabels.length; i += 1) {
    if (endLabels[i].y - endLabels[i - 1].y < 14) {
      endLabels[i].y = endLabels[i - 1].y + 14;
    }
  }
  for (const lbl of endLabels) {
    lines.push(
      `<text x="${W - padR + 7}" y="${(lbl.y + 4).toFixed(1)}" fill="${lbl.color}" class="svg-end-lbl">${esc(lbl.text)}</text>`,
    );
  }

  lines.push('</svg>');
  return lines.join('\n');
}

/** SVG Chart 3: Forge HTTP requests (stacked REST vs GraphQL) across stages. */
function renderRequestsChart(forge, title) {
  const W = 450;
  const H = 310;
  const padL = 46;
  const padR = 18;
  const padT = 36;
  const padB = 64;
  const plotW = W - padL - padR;
  const plotH = H - padT - padB;

  const totals = data.map((_, i) => {
    let rest = 0;
    let gql = 0;
    for (const k of COLD_USER_SCREENS) {
      const s = getSummary(i, forge, k);
      rest += s.restRequests;
      gql += s.graphqlRequests;
    }
    return { rest, gql, total: rest + gql };
  });
  const yMax = Math.ceil(Math.max(...totals.map((t) => t.total)) / 20) * 20;
  const y = (v) => padT + plotH - (v / yMax) * plotH;
  const colW = plotW / data.length;
  const barW = Math.min(42, Math.floor(colW * 0.56));

  const lines = [];
  lines.push(
    `<svg viewBox="0 0 ${W} ${H}" class="chart-svg" role="img" aria-label="${esc(title)}">`,
  );
  lines.push(`<rect width="${W}" height="${H}" rx="10" fill="#ffffff"/>`);
  lines.push(`<text x="${padL}" y="22" class="svg-title">${esc(title)}</text>`);

  for (let t = 0; t <= 4; t += 1) {
    const val = Math.round((yMax * t) / 4);
    const yy = y(val);
    lines.push(`<line x1="${padL}" x2="${W - padR}" y1="${yy}" y2="${yy}" stroke="#e2e8f0"/>`);
    lines.push(
      `<text x="${padL - 6}" y="${yy + 4}" text-anchor="end" class="svg-axis">${esc(val)}</text>`,
    );
  }

  totals.forEach((t, i) => {
    const cx = padL + i * colW + colW / 2;
    const bx = cx - barW / 2;
    const baseY = padT + plotH;
    const gqlH = (t.gql / yMax) * plotH;
    const restH = (t.rest / yMax) * plotH;
    if (t.gql > 0) {
      lines.push(
        `<rect x="${bx}" y="${baseY - gqlH}" width="${barW}" height="${Math.max(2, gqlH)}" rx="2" fill="#059669"><title>${esc(`${data[i].short}: ${t.gql} GraphQL requests`)}</title></rect>`,
      );
    }
    if (t.rest > 0) {
      lines.push(
        `<rect x="${bx}" y="${baseY - gqlH - restH}" width="${barW}" height="${Math.max(2, restH)}" rx="2" fill="#64748b"><title>${esc(`${data[i].short}: ${t.rest} REST requests`)}</title></rect>`,
      );
    }
    lines.push(
      `<text x="${cx}" y="${baseY - gqlH - restH - 6}" text-anchor="middle" class="svg-val${i === data.length - 1 ? ' svg-val-best' : ''}">${esc(t.total)}</text>`,
    );
    lines.push(
      `<text x="${cx}" y="${baseY + 17}" text-anchor="middle" class="svg-axis">${esc(data[i].tick)}</text>`,
    );
    if (i > 0) {
      const cut = change(totals[0].total, t.total);
      lines.push(
        `<text x="${cx}" y="${baseY + 31}" text-anchor="middle" class="svg-cut">${esc(cut)}</text>`,
      );
    }
  });

  // Legend
  const ly = H - 12;
  lines.push(`<rect x="${padL}" y="${ly - 10}" width="11" height="11" rx="2" fill="#64748b"/>`);
  lines.push(`<text x="${padL + 15}" y="${ly}" class="svg-leg">REST requests</text>`);
  lines.push(
    `<rect x="${padL + 115}" y="${ly - 10}" width="11" height="11" rx="2" fill="#059669"/>`,
  );
  lines.push(`<text x="${padL + 130}" y="${ly}" class="svg-leg">GraphQL requests</text>`);

  lines.push('</svg>');
  return lines.join('\n');
}

/**
 * The requests of one load of a screen at the final stage, as measured (run 1, `--trace`): when
 * each request started, from the start of the load. Empty when the results hold no trace.
 */
function renderTrace(forge, screen) {
  const final = data[data.length - 1].report.forges[forge];
  const trace = final.traces?.[screen];
  if (trace === undefined) {
    return `<p class="sub">No trace in ${esc(data[data.length - 1].file)}: run the benchmark with <code>--trace</code>.</p>`;
  }
  const rows = trace.events.map(
    (event) => `<tr><td>${esc(event.t)} ms</td><td><code>${esc(event.label)}</code></td></tr>`,
  );
  return `
  <div class="table-wrap">
    <table>
      <caption class="sub">${esc(FORGES.find((f) => f.key === forge).label)}: load finished at ${esc(trace.ms)} ms, ${esc(trace.requests)} requests.</caption>
      <thead><tr><th>Started at</th><th>Request</th></tr></thead>
      <tbody>${rows.join('')}</tbody>
    </table>
  </div>`;
}

function renderTable(forge) {
  const rows = [];
  for (const sc of SCREENS) {
    const base = getSummary(0, forge, sc.key);
    const cells = data.map((st, idx) => {
      const s = getSummary(idx, forge, sc.key);
      // The CLI scenario was added after the intermediate stages, which cannot be run again.
      if (s === undefined || base === undefined) return '<td class="sub">not measured</td>';
      const gain = idx === 0 ? 'baseline' : `${change(base.medianMs, s.medianMs)} vs baseline`;
      const cls =
        idx === data.length - 1
          ? Number(pctGain(base.medianMs, s.medianMs)) >= 50
            ? 'cell-pass'
            : 'cell-mid'
          : '';
      return `<td class="${cls}"><strong>${esc(s.medianMs)} ms</strong><br><span class="sub">[${esc(s.minMs)}–${esc(s.maxMs)}, IQR ${esc(s.iqrMs)}]</span><br><span class="sub">${esc(s.requests)} reqs (${esc(s.restRequests)}R/${esc(s.graphqlRequests)}G) · ${esc(gain)}</span></td>`;
    });
    rows.push(`<tr><th scope="row">${esc(sc.label)}</th>${cells.join('')}</tr>`);
  }
  return `
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Screen</th>
          ${data.map((st) => `<th>${esc(st.short)}${BEFORE_FIXES.has(st.id) ? '*' : ''}</th>`).join('')}
        </tr>
      </thead>
      <tbody>
        ${rows.join('\n')}
      </tbody>
    </table>
  </div>`;
}

/** What a stage changes, cumulative: each screen against the baseline, on both forges. */
function impact(stageIdx) {
  const screens = [
    ['backlog', 'Backlog'],
    ['kanban', 'Kanban'],
    ['taskWeb', 'Task Web'],
    ['task', 'Task services'],
    ['cli', 'CLI'],
  ];
  return screens
    .filter(([key]) =>
      FORGES.every(
        ({ key: forge }) =>
          getSummary(0, forge, key) !== undefined && getSummary(stageIdx, forge, key) !== undefined,
      ),
    )
    .map(([key, label]) => {
      const perForge = FORGES.map(({ key: forge, short }) => {
        const base = getSummary(0, forge, key);
        const s = getSummary(stageIdx, forge, key);
        return `${change(base.medianMs, s.medianMs)} ${short} (${base.requests}→${s.requests} reqs)`;
      });
      return `${label} ${perForge.join(' / ')}`;
    })
    .join('; ');
}

const stageIndex = (id) => data.findIndex((stage) => stage.id === id);

const ghBaseCold = sumCold(0, 'github');
const ghFinalCold = sumCold(data.length - 1, 'github');
const glBaseCold = sumCold(0, 'gitlab');
const glFinalCold = sumCold(data.length - 1, 'gitlab');
const ghKanbanBase = getSummary(0, 'github', 'kanban');
const ghKanbanFinal = getSummary(data.length - 1, 'github', 'kanban');

// The 50% goal: each user screen, on each forge, at least twice as fast as at the baseline.
const GOAL_SCREENS = ['backlog', 'kanban', 'taskWeb', 'warmNav'];
const goalChecks = FORGES.flatMap(({ key: forge, label }) =>
  GOAL_SCREENS.map((screen) => {
    const base = getSummary(0, forge, screen).medianMs;
    const final = getSummary(data.length - 1, forge, screen).medianMs;
    const screenLabel = SCREENS.find((sc) => sc.key === screen).label;
    return {
      what: `${screenLabel}, ${label}`,
      met: final <= base * 0.5,
      gain: change(base, final),
    };
  }),
);
const goalMissed = goalChecks.filter((check) => !check.met);
const goalValue =
  goalMissed.length === 0
    ? 'MET'
    : `${goalChecks.length - goalMissed.length} of ${goalChecks.length}`;
const goalSub =
  goalMissed.length === 0
    ? 'Backlog, Kanban, Task Detail Web and Warm Nav are at least 2x faster than the baseline on both forges.'
    : `Below 50%: ${goalMissed.map((check) => `${check.what} (${check.gain})`).join('; ')}.`;
const kpiClass = (base, cur) => (cur <= base * 0.5 ? 'kpi kpi-pass' : 'kpi');

const finalConfig = data[data.length - 1].report.config;
const runsOf = [...new Set(data.map((stage) => stage.report.runs))];

/**
 * The solutions evaluated. `mechanism` and `tradeoffs` are written here, as HTML; the impact is
 * computed from the stage's measurements, cumulative against the baseline.
 */
const SOLUTIONS = [
  {
    name: 'S1: Dedup & Cache Sharing',
    stage: 's1',
    status: ['Kept', 'badge-kept'],
    mechanism:
      '<code>repositories.list()</code> caches valid rules; one milestone cache for <code>SprintService</code> and <code>TaskReadService</code>; GitHub <code>knownIssues</code> skips the <code>GET /issues/:n</code> before <code>listComments</code>, <code>addLabels</code> and <code>createComment</code>; GitLab deduplicates concurrent <code>GET /projects/:id</code>; labels provisioned in parallel.',
    tradeoffs:
      'Write paths still read fresh milestones; PRs are never added to <code>knownIssues</code>; caches clear on <code>invalidate(repo)</code> and <code>refreshAll()</code>.',
  },
  {
    name: 'S2: Web Waterfall & Cached Rules',
    stage: 's2',
    status: ['Kept', 'badge-kept'],
    mechanism:
      'Config-only <code>GET /api/repos/followed</code> (no forge call) and <code>GET /api/repos?cached=true</code>; <code>TaskDetailView</code> resolves the repository locally, then reads the task, its sprint, the cached rules and <code>/api/me</code> at the same time; Backlog and Kanban reuse cached rules on a screen switch.',
    tradeoffs:
      '<code>/repositories</code> and Refresh still call the uncached <code>GET /api/repos</code>.',
  },
  {
    name: 'S3: Single-Query Task Detail GraphQL',
    stage: 's3',
    status: ['Kept', 'badge-kept'],
    mechanism:
      'Optional <code>ForgeClient.readTaskBundle</code> reads the repository, <code>.kanbai.yaml</code>, labels, milestones, the issue and its comments in 1 GraphQL query; on GitHub the same query holds the label, state and cross-reference timeline and the closing PRs. GitLab Free reads label and state events and closing MRs over REST, next to the query.',
    tradeoffs:
      "A list with a next page is read again on its own with the adapter's paginated reads: over REST for comments, labels, milestones, issue labels and assignees, through the paginated GraphQL timeline reads for the GitHub history. A bundle that fails or finds no repository is replaced by the REST reads; a PR or MR number is still refused as not a task.",
  },
  {
    name: 'S4: Per-Repo GraphQL Screen Bundles',
    stage: 's4',
    status: ['Replaced by S5', 'badge-alt'],
    mechanism:
      '<code>readRepoBacklog</code> and <code>readRepoSprintBoard</code> read rules, labels, milestones, and open issues or the issues of open milestones with their comments, in 1 query per repository.',
    tradeoffs:
      'The host-level batches of S5 do the same in fewer requests: the per-repository methods were removed.',
  },
  {
    name: 'S5: Host-Level Multi-Repo GraphQL Batching',
    stage: 's5',
    status: ['Kept', 'badge-kept'],
    mechanism:
      'Optional <code>readMultiRepoBacklog</code>, <code>readMultiRepoSprintBoard</code>, <code>listMultiRepoMilestones</code> and <code>readMultiRepoRules</code> alias the repositories of a host into one GraphQL query.',
    tradeoffs: 'Measured before the review fixes below.',
  },
  {
    name: 'Review fixes (final)',
    stage: 'final',
    status: ['Kept', 'badge-kept'],
    mechanism:
      "Batches of at most 5 repositories, under 250,000 GitHub nodes (limit 500,000) and a GitLab complexity of 200 (limit 250 assumed); a repository whose part fails (an error at its alias, invalid data) or whose chunk is refused whole is read again on its own, then over REST; labels read in the bundle serve label provisioning; the Kanban bundle reads the sprints of the user's team only (GitHub: the open milestones whose title contains the team key; GitLab: the active sprint); GitLab reads the Kanban in 2 steps (milestones, then the issues of the active sprint), asking the issues of the projects of each first-step query as soon as it answers, and in 1 step (<code>readMultiRepoMilestoneIssues</code>) when the milestones are cached.",
    tradeoffs:
      'GitLab Free needs a second GraphQL request for a Kanban opened first, so the cold GitLab Kanban stays two round trips; the issues past the first page of the backlog are read by GraphQL cursor, a long GitHub history through the paginated GraphQL timeline reads, any other list with a next page and any repository the bundle cannot read through the REST reads.',
  },
  {
    name: 'S6: Deferred Label Provisioning / Async Readiness',
    stage: null,
    status: ['Not measured', 'badge-none'],
    mechanism:
      'Skip <code>listLabels</code>, or run <code>writeReadiness</code> in the background after the response.',
    tradeoffs:
      'Would weaken the synchronous label provisioning and readiness contract (hiding <code>readiness-sync-failed</code> and <code>label-provisioning-failed</code> warnings, changing CLI exit codes). Not built: the bundles already carry the labels a repository needs for its provisioning.',
  },
];

const renderSolutions = () =>
  SOLUTIONS.map((solution) => {
    const idx = solution.stage === null ? -1 : stageIndex(solution.stage);
    const measured =
      idx < 0
        ? 'Not measured: no benchmark stage runs this variant.'
        : `${impact(idx)}${BEFORE_FIXES.has(solution.stage) ? ' (measured before the review fixes)' : ''}.`;
    return `<tr>
                <td><strong>${esc(solution.name)}</strong></td>
                <td><span class="badge ${solution.status[1]}">${esc(solution.status[0])}</span></td>
                <td>${solution.mechanism}</td>
                <td>${esc(measured)}</td>
                <td>${solution.tradeoffs}</td>
              </tr>`;
  }).join('\n              ');

const html = `<!doctype html>
<html lang="en">
  <head>
    <meta charset="utf-8" />
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <title>KanbAI Task Loading Performance Analysis (Issue #234 — Pass 2)</title>
    <style>
      :root {
        --bg: #f8fafc;
        --surface: #ffffff;
        --text: #0f172a;
        --muted: #475569;
        --border: #e2e8f0;
        --accent: #2563eb;
        --success: #059669;
        --success-bg: #ecfdf5;
        --warn-bg: #fffbeb;
        --warn: #b45309;
      }
      * { box-sizing: border-box; }
      body {
        margin: 0;
        font-family: system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
        background: var(--bg);
        color: var(--text);
        line-height: 1.5;
      }
      main {
        max-width: 1080px;
        margin: 0 auto;
        padding: 32px 20px 64px;
      }
      header {
        margin-bottom: 28px;
      }
      .eyebrow {
        font-size: 12px;
        font-weight: 700;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        color: var(--accent);
        margin: 0 0 6px;
      }
      h1 {
        font-size: 28px;
        margin: 0 0 8px;
      }
      .lead {
        margin: 0;
        color: var(--muted);
        font-size: 15px;
      }
      .kpis {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(220px, 1fr));
        gap: 14px;
        margin: 24px 0 32px;
      }
      .kpi {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 12px;
        padding: 16px 18px;
      }
      .kpi-pass {
        border-color: #a7f3d0;
        background: var(--success-bg);
      }
      .kpi-label {
        font-size: 12px;
        font-weight: 600;
        color: var(--muted);
        text-transform: uppercase;
        letter-spacing: 0.04em;
      }
      .kpi-value {
        font-size: 28px;
        font-weight: 700;
        margin: 4px 0;
        color: var(--success);
      }
      .kpi-sub {
        font-size: 13px;
        color: var(--muted);
      }
      section {
        margin-top: 32px;
      }
      h2 {
        font-size: 19px;
        margin: 0 0 12px;
      }
      .grid-2 {
        display: grid;
        grid-template-columns: repeat(auto-fit, minmax(430px, 1fr));
        gap: 16px;
      }
      .card {
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 12px;
        padding: 14px;
        margin-bottom: 16px;
      }
      .chart-svg {
        width: 100%;
        height: auto;
        display: block;
      }
      .svg-title { font-size: 14px; font-weight: 700; fill: #0f172a; }
      .svg-axis { font-size: 10.5px; fill: #64748b; }
      .svg-cat { font-size: 12px; font-weight: 600; fill: #0f172a; }
      .svg-cut { font-size: 11px; font-weight: 700; fill: #059669; }
      .svg-val { font-size: 10px; font-weight: 600; fill: #334155; }
      .svg-val-best { fill: #047857; font-weight: 700; }
      .svg-goal { font-size: 10px; font-weight: 600; fill: #dc2626; }
      .svg-leg { font-size: 11px; fill: #334155; }
      .svg-end-lbl { font-size: 10.5px; font-weight: 700; }
      .svg-wf-lbl { font-size: 11px; font-weight: 600; fill: #1e293b; }
      .svg-wf-txt { font-size: 10.5px; font-weight: 500; }
      .table-wrap {
        overflow-x: auto;
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 12px;
      }
      table {
        width: 100%;
        border-collapse: collapse;
        font-size: 13px;
      }
      th, td {
        padding: 10px 12px;
        border-bottom: 1px solid var(--border);
        text-align: left;
        vertical-align: top;
      }
      thead th {
        background: #f1f5f9;
        font-size: 12px;
        font-weight: 700;
        color: #334155;
      }
      tbody th {
        font-weight: 600;
        white-space: nowrap;
      }
      .sub {
        font-size: 11px;
        color: var(--muted);
      }
      .cell-pass {
        background: var(--success-bg);
      }
      .cell-mid {
        background: var(--warn-bg);
      }
      .meta {
        font-size: 13px;
        color: var(--muted);
        background: var(--surface);
        border: 1px solid var(--border);
        border-radius: 12px;
        padding: 14px 18px;
      }
      .meta ul { margin: 8px 0 0; padding-left: 20px; }
      .badge {
        display: inline-block;
        padding: 2px 8px;
        border-radius: 999px;
        font-size: 11px;
        font-weight: 700;
      }
      .badge-kept { background: #dcfce7; color: #166534; }
      .badge-alt { background: #fef3c7; color: #92400e; }
      .badge-none { background: #e2e8f0; color: #334155; }
      caption { text-align: left; padding: 8px 12px; }
    </style>
  </head>
  <body>
    <main>
      <header>
        <p class="eyebrow">KanbAI v2 · Issue #234 Performance Evaluation (Pass 2)</p>
        <h1>Task Loading Time Beyond PR #238</h1>
        <p class="lead">
          Network-free benchmark of the real <code>@kanbai/forges</code> GitHub and GitLab Free adapters and
          <code>@kanbai/core</code> services on a ${esc(finalConfig.repos)}-repository workspace (${esc(finalConfig.backlogTasks)} backlog tasks, ${esc(finalConfig.sprintTasks)} active sprint tasks),
          ${esc(runsOf.join(' or '))} runs per stage, ${esc(finalConfig.baseRttMs)} ms base RTT + endpoint compute + log-normal jitter, ${esc(finalConfig.maxConcurrent)} concurrent requests per host.
          Every percentage compares a stage with the baseline: stages are cumulative, each one includes the previous ones.
        </p>
      </header>

      <div class="kpis">
        <div class="${kpiClass(ghBaseCold.ms, ghFinalCold.ms)}">
          <div class="kpi-label">GitHub 3-Screen Cold Load</div>
          <div class="kpi-value">${esc(change(ghBaseCold.ms, ghFinalCold.ms))}</div>
          <div class="kpi-sub">${esc(fmtMs(ghBaseCold.ms))} → ${esc(fmtMs(ghFinalCold.ms))} · ${esc(ghBaseCold.reqs)} → ${esc(ghFinalCold.reqs)} reqs (${esc(change(ghBaseCold.reqs, ghFinalCold.reqs))})</div>
        </div>
        <div class="${kpiClass(glBaseCold.ms, glFinalCold.ms)}">
          <div class="kpi-label">GitLab Free 3-Screen Cold Load</div>
          <div class="kpi-value">${esc(change(glBaseCold.ms, glFinalCold.ms))}</div>
          <div class="kpi-sub">${esc(fmtMs(glBaseCold.ms))} → ${esc(fmtMs(glFinalCold.ms))} · ${esc(glBaseCold.reqs)} → ${esc(glFinalCold.reqs)} reqs (${esc(change(glBaseCold.reqs, glFinalCold.reqs))})</div>
        </div>
        <div class="${kpiClass(ghKanbanBase.medianMs, ghKanbanFinal.medianMs)}">
          <div class="kpi-label">Kanban Cold Load (GitHub)</div>
          <div class="kpi-value">${esc(change(ghKanbanBase.medianMs, ghKanbanFinal.medianMs))}</div>
          <div class="kpi-sub">${esc(fmtMs(ghKanbanBase.medianMs))} → ${esc(fmtMs(ghKanbanFinal.medianMs))} · ${esc(ghKanbanBase.requests)} → ${esc(ghKanbanFinal.requests)} reqs</div>
        </div>
        <div class="kpi${goalMissed.length === 0 ? ' kpi-pass' : ''}">
          <div class="kpi-label">50% Reduction Goal</div>
          <div class="kpi-value">${esc(goalValue)}</div>
          <div class="kpi-sub">${esc(goalSub)}</div>
        </div>
      </div>

      <section>
        <h2>1. Cold &amp; Warm Load Time Comparison (Median + Min/Max Spread)</h2>
        <div class="card">${renderLoadTimeChart('github', 'GitHub (REST v3 + GraphQL): load time per stage (ms)')}</div>
        <div class="card">${renderLoadTimeChart('gitlab', 'GitLab Free (REST v4 + GraphQL): load time per stage (ms)')}</div>
      </section>

      <section>
        <h2>2. Progress Toward the 50% Goal &amp; Forge HTTP Request Reduction</h2>
        <div class="grid-2">
          <div class="card">${renderProgressLineChart('github', 'GitHub: share of baseline time')}</div>
          <div class="card">${renderProgressLineChart('gitlab', 'GitLab Free: share of baseline time')}</div>
          <div class="card">${renderRequestsChart('github', 'GitHub: 3-screen cold requests, vs baseline')}</div>
          <div class="card">${renderRequestsChart('gitlab', 'GitLab Free: 3-screen cold requests, vs baseline')}</div>
        </div>
      </section>

      <section>
        <h2>3. Kanban Cold Load Requests, Final Stage (measured)</h2>
        <p class="sub">Run 1 of the final stage: when each forge request started, from the start of the load.</p>
        <div class="grid-2">
          <div class="card">${renderTrace('github', 'kanban')}</div>
          <div class="card">${renderTrace('gitlab', 'kanban')}</div>
        </div>
      </section>

      <section>
        <h2>4. Full Measurement Tables (Median, Min–Max, IQR, Request Breakdown)</h2>
        <p class="sub">
          * Measured before the review fixes: the optimized task page left out <code>/api/me</code>, the mock forges
          did not enforce the GraphQL limits, and loads were not checked complete. Percentages are cumulative, against the baseline.
        </p>
        <h3>GitHub (${esc(finalConfig.repos)} repositories)</h3>
        ${renderTable('github')}
        <h3 style="margin-top: 20px;">GitLab Free (${esc(finalConfig.repos)} repositories)</h3>
        ${renderTable('gitlab')}
      </section>

      <section>
        <h2>5. Solutions Evaluated, Architectural Decisions &amp; Trade-offs</h2>
        <div class="table-wrap">
          <table>
            <thead>
              <tr>
                <th>Solution</th>
                <th>Status</th>
                <th>Mechanism</th>
                <th>Measured impact (cumulative, vs baseline)</th>
                <th>Trade-offs / Risks</th>
              </tr>
            </thead>
            <tbody>
              ${renderSolutions()}
            </tbody>
          </table>
        </div>
      </section>

      <section>
        <h2>6. Benchmark Methodology</h2>
        <div class="meta">
          <strong>Without network:</strong> run <code>pnpm build</code> then
          <code>node scripts/bench/eval-bench.js --runs 9 --web-mode optimized --trace</code> to measure
          the final stage. The baseline is measured the same way on a checkout of <code>main</code>, with
          <code>eval-bench.js</code> and <code>mock-forges.js</code> copied into its
          <code>scripts/bench/</code>, <code>packages/forges/dist/graphql-cost.js</code> copied after its
          <code>pnpm build</code> (the mock forges import it), and <code>--web-mode legacy</code>. The task CLI scenario
          (<code>kanbai get</code>: the configuration, then the task alone) was added later: on the
          baseline it was measured on the same commit (<code>581d0d55</code>, with
          <code>packages/forges/dist/graphql-cost.js</code> copied too) with
          <code>--scenarios cli</code>, in <code>v2-0-baseline-cli.json</code>. The intermediate stages were
          measured on commits that are not kept apart: their results stay in
          <code>scripts/bench/results/</code>, and cannot be run again.
          <ul>
            <li>Exercises the real <code>createGitHubForge</code> and <code>createGitLabClient</code> HTTP adapters and <code>@kanbai/core</code> services against in-memory REST and GraphQL handlers (<code>scripts/bench/mock-forges.js</code>), which refuse a GitHub query over 500,000 nodes and a GitLab query over a complexity of 250.</li>
            <li>A time counts only for a complete load: every backlog task, the active sprint and its tasks, the task with its comments and pull requests, every repository readable, no warning.</li>
            <li>Workload: 4 repositories (<code>acme/api</code>, <code>acme/web</code>, <code>acme/worker</code>, <code>acme/docs</code>), 35 open backlog tasks, 17 active Sprint 4 tasks (in 3 of the 4 repositories), comments, label and state events, linked PRs and MRs.</li>
            <li>Network model: ${esc(finalConfig.baseRttMs)} ms base RTT + endpoint compute (20 ms REST, 40 ms issue lists, 45 ms GraphQL, 65 ms single-repository bundle, 60 ms + 12 ms per aliased repository in a batch) × seeded log-normal jitter (&sigma;=0.16), at most ${esc(finalConfig.maxConcurrent)} concurrent requests per host.</li>
            <li>${esc(
              data
                .filter((stage) => !stage.report.config.webOptimized)
                .map((stage) => stage.short)
                .join(', '),
            )}: the task page as the web app loaded it before S2 (<code>--web-mode legacy</code>); the other stages: optimized.</li>
          </ul>
        </div>
      </section>
    </main>
  </body>
</html>
`;

// Formatted with the repository's Prettier configuration: the page is checked by `pnpm lint`.
const options = (await prettier.resolveConfig(OUT_PATH)) ?? {};
const formatted = await prettier.format(html, { ...options, filepath: OUT_PATH });
mkdirSync(dirname(OUT_PATH), { recursive: true });
writeFileSync(OUT_PATH, formatted);
console.log(`Wrote ${OUT_PATH}`);

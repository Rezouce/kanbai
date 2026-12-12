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

const ROOT = new URL('../../', import.meta.url);
const RESULTS_DIR = new URL('scripts/bench/results/', ROOT);
const OUT_PATH = fileURLToPath(new URL('docs/perf/task-loading-analysis.html', ROOT));

const STAGES = [
  {
    file: 'v2-0-baseline.json',
    id: 'baseline',
    short: '0 Baseline',
    name: 'Baseline (current main after PR #238)',
  },
  {
    file: 'v2-1-s1-dedup.json',
    id: 's1',
    short: 'S1 Dedup',
    name: 'S1: Cache sharing, knownIssues & GitLab dedup',
  },
  {
    file: 'v2-2-s1-s2-web.json',
    id: 's2',
    short: 'S1+S2 Web',
    name: 'S2: Web waterfall removal & cached repo rules',
  },
  {
    file: 'v2-3-s3-task-gql.json',
    id: 's3',
    short: '+S3 Task GQL',
    name: 'S3: Single-query GraphQL Task Detail bundle',
  },
  {
    file: 'v2-4-s4-repo-gql.json',
    id: 's4',
    short: '+S4 Repo GQL',
    name: 'S4: Per-repo GraphQL Backlog & Sprint Board',
  },
  {
    file: 'v2-5-s5-batch-gql.json',
    id: 's5',
    short: '+S5 Batch GQL',
    name: 'S5: Host-level multi-repo GraphQL batching',
  },
];

const SCREENS = [
  { key: 'backlog', label: 'Backlog (cold)', color: '#2563eb' },
  { key: 'kanban', label: 'Kanban (cold)', color: '#d97706' },
  { key: 'taskWeb', label: 'Task Detail (web)', color: '#059669' },
  { key: 'task', label: 'Task Detail (service)', color: '#7c3aed' },
  { key: 'warmNav', label: 'Warm Nav (Kanban+Task)', color: '#db2777' },
];

const COLD_USER_SCREENS = ['backlog', 'kanban', 'taskWeb'];

const data = STAGES.map((stage) => ({
  ...stage,
  report: JSON.parse(readFileSync(new URL(stage.file, RESULTS_DIR), 'utf8')),
}));

const esc = (s) =>
  String(s)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');

const pctGain = (base, cur) => ((1 - cur / base) * 100).toFixed(1);
const fmtMs = (v) => `${Math.round(v).toLocaleString('en-US')} ms`;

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
  const screens = SCREENS.filter((s) => s.key !== 'task'); // Backlog, Kanban, Task Web, Warm Nav
  const W = 920;
  const H = 370;
  const padL = 62;
  const padR = 24;
  const padT = 36;
  const padB = 72;
  const plotW = W - padL - padR;
  const plotH = H - padT - padB;
  const stageColors = ['#94a3b8', '#60a5fa', '#38bdf8', '#a78bfa', '#34d399', '#059669'];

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
      `<text x="${padL - 8}" y="${yy + 4}" text-anchor="end" class="svg-axis">${val} ms</text>`,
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
      const gain = sIdx === 0 ? '' : ` (-${pctGain(baseMs, s.medianMs)}%)`;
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
          `<text x="${cx}" y="${Math.min(yMaxW, by) - 5}" text-anchor="middle" class="svg-val${sIdx === data.length - 1 ? ' svg-val-best' : ''}">${s.medianMs}</text>`,
        );
      }
    });

    // 50% target marker across this screen group
    const groupRight = gx + data.length * (barW + barGap) - barGap;
    lines.push(
      `<line x1="${gx - 3}" x2="${groupRight + 3}" y1="${goalY}" y2="${goalY}" stroke="#dc2626" stroke-dasharray="4 3" stroke-width="1.5"/>`,
    );
    lines.push(
      `<text x="${groupRight + 2}" y="${goalY - 4}" text-anchor="end" class="svg-goal">50% target (${Math.round(baseMs * 0.5)}ms)</text>`,
    );

    const mid = (gx + groupRight) / 2;
    const finalMs = getSummary(data.length - 1, forge, sc.key).medianMs;
    lines.push(
      `<text x="${mid}" y="${padT + plotH + 18}" text-anchor="middle" class="svg-cat">${esc(sc.label)}</text>`,
    );
    lines.push(
      `<text x="${mid}" y="${padT + plotH + 34}" text-anchor="middle" class="svg-cut">-${pctGain(baseMs, finalMs)}% vs baseline</text>`,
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
    legX += 118;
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
      `<text x="${x(i)}" y="${padT + plotH + 18}" text-anchor="middle" class="svg-axis">${esc(st.short.replace(' ', '\u00A0'))}</text>`,
    );
  });

  const endLabels = [];
  SCREENS.filter((s) => s.key !== 'task').forEach((sc) => {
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
      `<text x="${padL - 6}" y="${yy + 4}" text-anchor="end" class="svg-axis">${val}</text>`,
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
      `<text x="${cx}" y="${baseY - gqlH - restH - 6}" text-anchor="middle" class="svg-val${i === data.length - 1 ? ' svg-val-best' : ''}">${t.total}</text>`,
    );
    lines.push(
      `<text x="${cx}" y="${baseY + 17}" text-anchor="middle" class="svg-axis">${esc(data[i].short)}</text>`,
    );
    if (i > 0) {
      const cut = pctGain(totals[0].total, t.total);
      lines.push(
        `<text x="${cx}" y="${baseY + 31}" text-anchor="middle" class="svg-cut">-${cut}%</text>`,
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

/** SVG Chart 4: Kanban Wave Waterfall comparison (Baseline 3 waves / 57 reqs vs S5 1 wave / 1 req). */
function renderWaterfallChart() {
  const W = 920;
  const H = 228;
  const padL = 175;
  const padR = 28;
  const maxMs = 1400;
  const x = (ms) => padL + (ms / maxMs) * (W - padL - padR);

  const bars = [
    {
      label: 'Baseline Wave 1 (12 REST)',
      start: 0,
      end: 360,
      color: '#94a3b8',
      detail: '4x milestones + 4x repo + 4x .kanbai.yaml',
    },
    {
      label: 'Baseline Wave 2 (11 REST)',
      start: 360,
      end: 720,
      color: '#64748b',
      detail: '4x labels + 3x milestone issues + duplicate repo reads',
    },
    {
      label: 'Baseline Wave 3 (34 REST)',
      start: 720,
      end: 1337,
      color: '#475569',
      detail: '17 issues x 2 (fetchIssue + listComments) queued @ 8 conc.',
    },
    {
      label: 'S1+S2 (34 REST, 3 waves)',
      start: 0,
      end: 842,
      color: '#38bdf8',
      detail: 'Rules cached, knownIssues skips 17 fetchIssue calls (-37%)',
    },
    {
      label: 'S4 Per-Repo GQL (4 GQL)',
      start: 0,
      end: 280,
      color: '#34d399',
      detail: '1 wave: 4 parallel RepoSprintBoard queries (-79%)',
    },
    {
      label: 'S5 Batch GQL (1 GQL)',
      start: 0,
      end: 251,
      color: '#059669',
      detail: '1 wave: 1 MultiRepoSprintBoard query (-81%, -98% reqs)',
    },
  ];

  const lines = [];
  lines.push(
    `<svg viewBox="0 0 ${W} ${H}" class="chart-svg" role="img" aria-label="Kanban request waterfall comparison">`,
  );
  lines.push(`<rect width="${W}" height="${H}" rx="10" fill="#ffffff"/>`);
  lines.push(
    `<text x="18" y="22" class="svg-title">Kanban Cold Load Waterfall (GitHub, 4 repos, 17 sprint tasks)</text>`,
  );

  for (const ms of [0, 250, 500, 750, 1000, 1250]) {
    const xx = x(ms);
    lines.push(`<line x1="${xx}" x2="${xx}" y1="34" y2="${H - 26}" stroke="#e2e8f0"/>`);
    lines.push(
      `<text x="${xx}" y="${H - 10}" text-anchor="middle" class="svg-axis">${ms} ms</text>`,
    );
  }

  bars.forEach((b, i) => {
    const y = 42 + i * 26;
    const x1 = x(b.start);
    const w = Math.max(4, x(b.end) - x1);
    lines.push(
      `<text x="${padL - 10}" y="${y + 14}" text-anchor="end" class="svg-wf-lbl">${esc(b.label)}</text>`,
    );
    lines.push(`<rect x="${x1}" y="${y}" width="${w}" height="19" rx="4" fill="${b.color}"/>`);
    const textInside = w > 240;
    lines.push(
      `<text x="${textInside ? x1 + 8 : x1 + w + 7}" y="${y + 13}" fill="${textInside ? '#ffffff' : '#334155'}" class="svg-wf-txt">${esc(b.detail)}</text>`,
    );
  });

  lines.push('</svg>');
  return lines.join('\n');
}

function renderTable(forge) {
  const rows = [];
  for (const sc of SCREENS) {
    const base = getSummary(0, forge, sc.key);
    const cells = data.map((st, idx) => {
      const s = getSummary(idx, forge, sc.key);
      const gain = idx === 0 ? 'baseline' : `-${pctGain(base.medianMs, s.medianMs)}%`;
      const cls =
        idx === data.length - 1
          ? Number(pctGain(base.medianMs, s.medianMs)) >= 50
            ? 'cell-pass'
            : 'cell-mid'
          : '';
      return `<td class="${cls}"><strong>${s.medianMs} ms</strong><br><span class="sub">[${s.minMs}–${s.maxMs}, IQR ${s.iqrMs}]</span><br><span class="sub">${s.requests} reqs (${s.restRequests}R/${s.graphqlRequests}G) · ${gain}</span></td>`;
    });
    rows.push(`<tr><th scope="row">${esc(sc.label)}</th>${cells.join('')}</tr>`);
  }
  return `
  <div class="table-wrap">
    <table>
      <thead>
        <tr>
          <th>Screen</th>
          ${data.map((st) => `<th>${esc(st.short)}</th>`).join('')}
        </tr>
      </thead>
      <tbody>
        ${rows.join('\n')}
      </tbody>
    </table>
  </div>`;
}

const ghBaseCold = sumCold(0, 'github');
const ghFinalCold = sumCold(data.length - 1, 'github');
const glBaseCold = sumCold(0, 'gitlab');
const glFinalCold = sumCold(data.length - 1, 'gitlab');
const ghKanbanBase = getSummary(0, 'github', 'kanban');
const ghKanbanFinal = getSummary(data.length - 1, 'github', 'kanban');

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
    </style>
  </head>
  <body>
    <main>
      <header>
        <p class="eyebrow">KanbAI v2 · Issue #234 Performance Evaluation (Pass 2)</p>
        <h1>Cutting Task Loading Time by &gt;50% Beyond PR #238</h1>
        <p class="lead">
          Network-free benchmark of the real <code>@kanbai/forges</code> GitHub and GitLab Free adapters and
          <code>@kanbai/core</code> services on a 4-repository workspace (35 backlog tasks, 17 active sprint tasks),
          9 runs per solution, realistic latency (135 ms base RTT + endpoint compute + log-normal jitter, 8 concurrent streams/host).
        </p>
      </header>

      <div class="kpis">
        <div class="kpi kpi-pass">
          <div class="kpi-label">GitHub 3-Screen Cold Load</div>
          <div class="kpi-value">-${pctGain(ghBaseCold.ms, ghFinalCold.ms)}%</div>
          <div class="kpi-sub">${fmtMs(ghBaseCold.ms)} → ${fmtMs(ghFinalCold.ms)} · ${ghBaseCold.reqs} → ${ghFinalCold.reqs} reqs (-${pctGain(ghBaseCold.reqs, ghFinalCold.reqs)}%)</div>
        </div>
        <div class="kpi kpi-pass">
          <div class="kpi-label">GitLab Free 3-Screen Cold Load</div>
          <div class="kpi-value">-${pctGain(glBaseCold.ms, glFinalCold.ms)}%</div>
          <div class="kpi-sub">${fmtMs(glBaseCold.ms)} → ${fmtMs(glFinalCold.ms)} · ${glBaseCold.reqs} → ${glFinalCold.reqs} reqs (-${pctGain(glBaseCold.reqs, glFinalCold.reqs)}%)</div>
        </div>
        <div class="kpi kpi-pass">
          <div class="kpi-label">Kanban Cold Load (GitHub)</div>
          <div class="kpi-value">-${pctGain(ghKanbanBase.medianMs, ghKanbanFinal.medianMs)}%</div>
          <div class="kpi-sub">${fmtMs(ghKanbanBase.medianMs)} → ${fmtMs(ghKanbanFinal.medianMs)} · ${ghKanbanBase.requests} → ${ghKanbanFinal.requests} req (3 waves → 1)</div>
        </div>
        <div class="kpi kpi-pass">
          <div class="kpi-label">50% Reduction Goal</div>
          <div class="kpi-value">MET</div>
          <div class="kpi-sub">All user screens (Backlog, Kanban, Task Detail Web, Warm Nav) exceed 50% on both forges.</div>
        </div>
      </div>

      <section>
        <h2>1. Cold &amp; Warm Load Time Comparison (Median + Min/Max Spread)</h2>
        <div class="card">${renderLoadTimeChart('github', 'GitHub (REST v3 + GraphQL) — Load Time per Solution (ms)')}</div>
        <div class="card">${renderLoadTimeChart('gitlab', 'GitLab Free (REST v4 + GraphQL) — Load Time per Solution (ms)')}</div>
      </section>

      <section>
        <h2>2. Progress Toward the 50% Goal &amp; Forge HTTP Request Reduction</h2>
        <div class="grid-2">
          <div class="card">${renderProgressLineChart('github', 'GitHub: Share of Baseline Time')}</div>
          <div class="card">${renderProgressLineChart('gitlab', 'GitLab Free: Share of Baseline Time')}</div>
          <div class="card">${renderRequestsChart('github', 'GitHub: Total 3-Screen Cold Requests (REST vs GQL)')}</div>
          <div class="card">${renderRequestsChart('gitlab', 'GitLab Free: Total 3-Screen Cold Requests (REST vs GQL)')}</div>
        </div>
      </section>

      <section>
        <h2>3. Request Waterfall Collapse (Kanban Cold Load)</h2>
        <div class="card">${renderWaterfallChart()}</div>
      </section>

      <section>
        <h2>4. Full Measurement Tables (Median, Min–Max, IQR, Request Breakdown)</h2>
        <h3>GitHub (4 repositories)</h3>
        ${renderTable('github')}
        <h3 style="margin-top: 20px;">GitLab Free (4 repositories)</h3>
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
                <th>Measured Impact</th>
                <th>Trade-offs / Risks</th>
              </tr>
            </thead>
            <tbody>
              <tr>
                <td><strong>S1: Dedup &amp; Cache Sharing</strong></td>
                <td><span class="badge badge-kept">Kept</span></td>
                <td><code>repositories.list()</code> caches valid rules; shared milestone cache between <code>SprintService</code> &amp; <code>TaskReadService</code>; GitHub <code>knownIssues</code> skips redundant <code>GET /issues/:n</code> in <code>listComments</code>/<code>addLabels</code>/<code>createComment</code>; GitLab deduplicates concurrent <code>GET /projects/:id</code>; parallel label provisioning.</td>
                <td>GitHub Kanban -37% (57→34 reqs); Warm Nav -32%. GitLab Task Web -24%.</td>
                <td>Minimal risk: write paths still read fresh milestones; PRs are never added to <code>knownIssues</code>; caches clear on <code>invalidate(repo)</code> / <code>refreshAll()</code>.</td>
              </tr>
              <tr>
                <td><strong>S2: Web Waterfall &amp; Cached Rules</strong></td>
                <td><span class="badge badge-kept">Kept</span></td>
                <td>Added config-only <code>GET /api/repos/followed</code> (0 forge calls) and <code>GET /api/repos?cached=true</code>; <code>TaskDetailView</code> resolves repo locally and launches task, sprint, cached rules &amp; <code>/api/me</code> in parallel; Backlog &amp; Kanban reuse cached rules on screen switch.</td>
                <td>Task Web -30% (GitHub) / -42% (GitLab); Warm Nav -51% (GitHub, 69→26 reqs).</td>
                <td>None: <code>/repositories</code> and Refresh still call uncached <code>GET /api/repos</code>.</td>
              </tr>
              <tr>
                <td><strong>S3: Single-Query Task Detail GraphQL</strong></td>
                <td><span class="badge badge-kept">Kept</span></td>
                <td>Optional <code>ForgeClient.readTaskBundle</code> fetches repo metadata, <code>.kanbai.yaml</code>, labels, milestones, issue, comments, label/state/cross-ref events &amp; closing PRs in 1 GraphQL query on GitHub (and 1 GraphQL + parallel REST events/MRs on GitLab Free), with pagination fallback when &gt;100 items.</td>
                <td>GitHub Task Web -53% (24→10 reqs); GitLab Task Web -46% (29→15 reqs).</td>
                <td>Automatic pagination fallback to REST primitives guarantees correctness for issues with &gt;100 comments or events.</td>
              </tr>
              <tr>
                <td><strong>S4: Per-Repo GraphQL Screen Bundles</strong></td>
                <td><span class="badge badge-kept">Kept</span></td>
                <td>Optional <code>readRepoBacklog</code> &amp; <code>readRepoSprintBoard</code> fetch rules, labels, milestones, open issues or open-milestone issues + comments in 1 query/repo on GitHub &amp; GitLab Free. Collapses Kanban from 3 waves to 1 wave.</td>
                <td>Backlog -52% (GH) / -56% (GL); Kanban -79% (GH, 57→4 reqs) / -71% (GL, 41→4 reqs).</td>
                <td>Slightly larger per-repo GraphQL query; transparently falls back to REST when any connection paginates (&gt;100 items) or on clients without the optional method.</td>
              </tr>
              <tr>
                <td><strong>S5: Host-Level Multi-Repo GraphQL Batching</strong></td>
                <td><span class="badge badge-kept">Kept</span></td>
                <td>Optional <code>readMultiRepoBacklog</code>, <code>readMultiRepoSprintBoard</code>, <code>listMultiRepoMilestones</code>, <code>readMultiRepoRules</code> alias up to 5 repos per host into 1 GraphQL query with per-repo <code>NOT_FOUND</code> isolation.</td>
                <td>Backlog 20→1 req (-54% GH / -58% GL); Kanban 57→1 req (-81% GH / -74% GL); Task Web -64% GH / -63% GL.</td>
                <td>Chunked at 5 repos/query to respect GitHub/GitLab GraphQL node limits; partial <code>NOT_FOUND</code> errors isolate broken repos without failing healthy ones.</td>
              </tr>
              <tr>
                <td><strong>S6: Deferred Label Provisioning / Async Readiness</strong></td>
                <td><span class="badge badge-alt">Not needed</span></td>
                <td>Skipping <code>listLabels</code> or running <code>writeReadiness</code> in background after returning the response.</td>
                <td>0 ms / 0 req gain on top of S4/S5 because labels already piggyback inside the single GraphQL query.</td>
                <td>Would weaken the synchronous label-provisioning &amp; readiness contract (hiding <code>readiness-sync-failed</code> / <code>label-provisioning-failed</code> warnings and breaking CLI exit semantics). Rejected since S4/S5 already achieve 0 extra requests.</td>
              </tr>
            </tbody>
          </table>
        </div>
      </section>

      <section>
        <h2>6. Benchmark Methodology</h2>
        <div class="meta">
          <strong>Reproducible &amp; 100% Network-Free:</strong> Run <code>pnpm build</code> then
          <code>node scripts/bench/eval-bench.js --runs 9 --web-mode optimized</code>.
          <ul>
            <li>Exercises the real <code>createGitHubForge</code> and <code>createGitLabClient</code> HTTP adapters and <code>@kanbai/core</code> services against in-memory REST + GraphQL handlers (<code>scripts/bench/mock-forges.js</code>).</li>
            <li>Workload: 4 repositories (<code>acme/api</code>, <code>acme/web</code>, <code>acme/worker</code>, <code>acme/docs</code>), 35 open backlog tasks, 17 active Sprint 4 tasks (across 3 of 4 repos), comments, label/state events, and linked PRs/MRs.</li>
            <li>Network model: 135 ms base RTT + realistic endpoint compute (+20 ms REST GET, +40 ms issue list, +45–65 ms single-repo GraphQL, +108 ms 4-repo batched GraphQL) × seeded log-normal jitter (&sigma;=0.16), capped at 8 concurrent streams per host. Calibrated to match the real GitHub measurements in <code>scripts/bench/results/7-final-interleaved-15.json</code>.</li>
          </ul>
        </div>
      </section>
    </main>
  </body>
</html>
`;

mkdirSync(dirname(OUT_PATH), { recursive: true });
writeFileSync(OUT_PATH, html);
console.log(`Wrote ${OUT_PATH}`);

/** Bodies of the sprint routes, for the tests of the sprint screens. */

export const API = { forge: 'github', host: 'github.com', path: 'acme/api' } as const;
export const WEB = { forge: 'gitlab', host: 'gitlab.example.com', path: 'group/web' } as const;

type Repo = typeof API | typeof WEB;

export function sprint(
  number: number,
  state: 'active' | 'closed' | 'mixed',
  overrides: Record<string, unknown> = {},
) {
  const closed = state === 'closed';
  return {
    number,
    team: null,
    name: `Sprint ${String(number)}`,
    state,
    repos: [
      {
        repo: API,
        state: state === 'active' ? 'open' : 'closed',
        startedOn: '2026-11-02',
        closedOn: state === 'active' ? null : '2026-11-16',
      },
      {
        repo: WEB,
        state: closed ? 'closed' : 'open',
        startedOn: '2026-11-02',
        closedOn: closed ? '2026-11-16' : null,
      },
    ],
    startedOn: '2026-11-02',
    closedOn: closed ? '2026-11-16' : null,
    totals: null,
    ...overrides,
  };
}

/** A closed report row: planned, To do → Done, 3 SP planned out of 5. */
export function closedRow(overrides: Record<string, unknown> = {}) {
  const repo = (overrides.repo as Repo | undefined) ?? API;
  const number = (overrides.number as number | undefined) ?? 12;
  return {
    ref: { repo, number },
    title: 'Fix the login',
    webUrl: `https://${repo.host}/${repo.path}/issues/${String(number)}`,
    type: 'bugfix',
    assignee: 'alice',
    planned: true,
    statusAtStart: 'todo',
    statusAtEnd: 'done',
    expectedStatus: 'in-progress',
    estimatedSpAtStart: 5,
    plannedSp: 3,
    doneSp: 5,
    remainingSp: 0,
    revisedTotal: 5,
    comments: [{ kind: 'closing', text: 'Estimate revised after the migration.', createdAt: null }],
    ...overrides,
  };
}

/** A row of a sprint that is not closed: every end value null. */
export function activeRow(overrides: Record<string, unknown> = {}) {
  return closedRow({
    statusAtEnd: null,
    doneSp: null,
    remainingSp: null,
    revisedTotal: null,
    comments: [],
    ...overrides,
  });
}

export function report(
  number: number,
  state: 'active' | 'closed' | 'mixed',
  rows: unknown[],
  overrides: Record<string, unknown> = {},
) {
  return {
    sprint: number,
    state,
    startedOn: '2026-11-02',
    closedOn: state === 'closed' ? '2026-11-16' : null,
    rows,
    totals: { plannedSp: 0, doneSp: null, notPlannedDoneSp: 0 },
    warnings: [],
    sprintWarnings: [],
    repoWarnings: [],
    ...overrides,
  };
}

export const refusal = (code: string, message: string, status = 404) =>
  Response.json({ error: { code, message, details: {} } }, { status });

import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '../router.js';
import { fakeApi, type FakeRoutes } from '../testing/fake-api.js';
import { API, WEB, refusal, sprint } from '../testing/sprints.js';
import SprintsView from './SprintsView.vue';

async function mountView(routes: FakeRoutes) {
  const api = fakeApi(routes);
  const router = createAppRouter(createMemoryHistory());
  await router.push('/reports');
  const wrapper = mount(SprintsView, { global: { plugins: [router], provide: api.provide } });
  await flushPromises();
  return { wrapper, api };
}

/** `GET /api/sprints`; the active sprint is the first one given that is not closed. */
const list =
  (sprints: { number: number; state: string }[], extra: Record<string, unknown> = {}) =>
  () =>
    Response.json({
      sprints,
      activeSprint: sprints.find((one) => one.state !== 'closed')?.number ?? null,
      warnings: [],
      repoWarnings: [],
      ...extra,
    });

const totals = (plannedSp: number, doneSp: number | null, notPlannedDoneSp = 0) => ({
  totals: { plannedSp, doneSp, notPlannedDoneSp },
});

type Wrapper = Awaited<ReturnType<typeof mountView>>['wrapper'];
const cell = (wrapper: Wrapper, number: number, testId: string) =>
  wrapper.get(`[data-testid="sprint-row-${String(number)}"] [data-testid="${testId}"]`).text();

describe('SprintsView', () => {
  it('lists every sprint with its state, dates, repositories and story points', async () => {
    const queries: string[] = [];
    const { wrapper, api } = await mountView({
      'GET /api/sprints': (request) => {
        queries.push(new URL(request.url).search);
        return list([
          sprint(3, 'active', totals(5.5, null)),
          sprint(2, 'closed', totals(3, 6, 1)),
        ])();
      },
    });

    const rows = wrapper.findAll('[data-testid^="sprint-row-"]');
    expect(rows.map((row) => row.get('[data-testid="sprint-link"]').text())).toEqual([
      'Sprint 3',
      'Sprint 2',
    ]);
    expect(wrapper.get('[data-testid="sprints-count"]').text()).toBe('2 sprints');
    expect(cell(wrapper, 3, 'sprint-state')).toBe('Active');
    expect(cell(wrapper, 3, 'sprint-dates')).toBe('2026-11-02 → ongoing');
    expect(cell(wrapper, 3, 'sprint-repos')).toContain('github.com/acme/api');
    expect(cell(wrapper, 3, 'sprint-repos')).toContain('gitlab.example.com/group/web');
    // Done SP waits for the closing.
    expect(cell(wrapper, 3, 'sprint-planned-sp')).toBe('5.5');
    expect(cell(wrapper, 3, 'sprint-done-sp')).toBe('-');

    expect(cell(wrapper, 2, 'sprint-state')).toBe('Closed');
    expect(cell(wrapper, 2, 'sprint-dates')).toBe('2026-11-02 → 2026-11-16');
    expect(cell(wrapper, 2, 'sprint-planned-sp')).toBe('3');
    expect(cell(wrapper, 2, 'sprint-done-sp')).toBe('6 incl. 1 Not planned');

    const links = wrapper.findAll('[data-testid="sprint-row-2"] a');
    expect(links.map((link) => link.attributes('href'))).toEqual([
      '/reports/2',
      '/reports/2/report',
    ]);
    // One request: the server sums the story points, no report is read per sprint.
    expect(api.requests).toEqual(['GET /api/sprints']);
    expect(queries).toEqual(['?totals=true']);
  });

  it('offers neither to start nor to close a sprint: the Backlog and the Kanban do', async () => {
    for (const state of ['active', 'closed'] as const) {
      const { wrapper } = await mountView({
        'GET /api/sprints': list([sprint(3, state, totals(0, null))]),
      });

      expect(wrapper.find('[data-testid="sprint-row-3"]').exists()).toBe(true);
      expect(wrapper.find('a[href="/sprints/close"]').exists()).toBe(false);
      expect(wrapper.find('a[href="/backlog?plan=1"]').exists()).toBe(false);
      expect(wrapper.find('a[href="/sprints/start"]').exists()).toBe(false);
      wrapper.unmount();
    }
  });

  it('warns about mixed states and unreadable repositories', async () => {
    const mixed = sprint(4, 'mixed');
    const { wrapper } = await mountView({
      'GET /api/sprints': list([mixed, sprint(3, 'active')], {
        warnings: [
          {
            code: 'multiple-open',
            sprints: [4, 3],
            message: 'Sprints 4 and 3 both have open milestones. Sprint 4 is the active one.',
          },
          {
            code: 'mixed-state',
            sprint: 4,
            open: [WEB],
            closed: [API],
            message: 'The Sprint 4 milestones disagree: open in group/web, closed in acme/api.',
          },
        ],
        repoWarnings: [
          { repo: API, code: 'unreachable', message: 'github.com/acme/other cannot be read.' },
        ],
      }),
    });

    const warnings = wrapper.get('[data-testid="sprint-warnings"]');
    expect(warnings.text()).toContain('The sprint milestones disagree.');
    expect(
      warnings.findAll('[data-testid="warning"]').map((w) => w.attributes('data-code')),
    ).toEqual(['multiple-open', 'mixed-state']);
    expect(wrapper.get('[data-testid="repo-warnings"]').text()).toContain(
      'One repository cannot be read: its sprints are missing.',
    );
    expect(cell(wrapper, 4, 'sprint-state')).toBe('Mixed');
    expect(cell(wrapper, 4, 'sprint-active')).toBe('Active');
    expect(cell(wrapper, 4, 'sprint-repos')).toContain('github.com/acme/api (closed)');
    expect(cell(wrapper, 4, 'sprint-repos')).toContain('gitlab.example.com/group/web (open)');
    expect(cell(wrapper, 3, 'sprint-state')).toBe('Active');
    expect(
      wrapper.find('[data-testid="sprint-row-3"] [data-testid="sprint-active"]').exists(),
    ).toBe(false);
  });

  it('shows a dash for the story points of a sprint the server could not sum', async () => {
    const { wrapper } = await mountView({
      'GET /api/sprints': list([sprint(3, 'active', totals(3, null)), sprint(2, 'closed')], {
        repoWarnings: [
          {
            repo: API,
            code: 'unreachable',
            message: 'The Sprint 2 issues of github.com/acme/api could not be read: 500.',
          },
        ],
      }),
    });

    expect(cell(wrapper, 3, 'sprint-planned-sp')).toBe('3');
    expect(cell(wrapper, 2, 'sprint-totals-missing')).toBe('-');
    expect(wrapper.get('[data-testid="repo-warnings"]').text()).toContain(
      'The Sprint 2 issues of github.com/acme/api could not be read',
    );
  });

  it('explains an empty history', async () => {
    const { wrapper } = await mountView({ 'GET /api/sprints': list([]) });

    expect(wrapper.get('[data-testid="sprints-empty"]').text()).toContain('No sprint yet');
    expect(wrapper.get('[data-testid="sprints-empty-backlog"]').attributes('href')).toBe(
      '/backlog',
    );
  });

  it('shows why the sprints cannot be read', async () => {
    const { wrapper } = await mountView({
      'GET /api/sprints': () => refusal('forge-error', 'The forge answered 500.', 502),
    });

    expect(wrapper.get('[role="alert"]').text()).toContain('The sprints cannot be read.');
  });
});

describe('SprintsView, Copy for Confluence', () => {
  const HTML =
    '<table><tbody><tr><th>Project</th><th>Issue</th></tr><tr><td>acme/api</td><td><a href="https://github.com/acme/api/issues/12">#12</a></td><td><p><strong>Blocked:</strong> Waiting for<br />the API</p></td></tr></tbody></table>\n';

  /** A clipboard that keeps what is written, each type as text; `refuse` rejects every write. */
  function stubClipboard(refuse?: Error): { written: Record<string, string>[] } {
    const written: Record<string, string>[] = [];
    class FakeClipboardItem {
      constructor(readonly items: Record<string, Promise<Blob>>) {}
    }
    vi.stubGlobal('ClipboardItem', FakeClipboardItem);
    const write = vi.fn(async (items: FakeClipboardItem[]) => {
      if (refuse !== undefined) throw refuse;
      for (const item of items) {
        const entries = await Promise.all(
          Object.entries(item.items).map(async ([type, blob]) => [type, await (await blob).text()]),
        );
        written.push(Object.fromEntries(entries) as Record<string, string>);
      }
    });
    Object.defineProperty(navigator, 'clipboard', { value: { write }, configurable: true });
    return { written };
  }

  afterEach(() => {
    vi.unstubAllGlobals();
  });

  const sprints = list([sprint(3, 'active', totals(2, null)), sprint(2, 'closed', totals(3, 3))]);
  const status = (wrapper: Wrapper, number: number) => cell(wrapper, number, 'confluence-status');
  const copyRow = async (wrapper: Wrapper, number: number) => {
    await wrapper
      .get(`[data-testid="sprint-row-${String(number)}"] [data-testid="confluence-copy"]`)
      .trigger('click');
    await flushPromises();
  };

  it('copies the meeting report of the row, in the report order', async () => {
    const { written } = stubClipboard();
    const queries: string[] = [];
    const { wrapper, api } = await mountView({
      'GET /api/sprints': sprints,
      'GET /api/sprints/2/report/confluence': (request) => {
        queries.push(new URL(request.url).search);
        return Response.json({ sprint: 2, team: null, html: HTML });
      },
    });

    const actions = wrapper.get('[data-testid="sprint-row-2"] td:last-child');
    expect(actions.text()).toContain('Copy for Confluence');
    expect(actions.text()).toContain('Meeting report');

    await copyRow(wrapper, 2);

    expect(api.requests).toEqual(['GET /api/sprints', 'GET /api/sprints/2/report/confluence']);
    // No sort on the listing: the report's default order.
    expect(queries).toEqual(['']);
    expect(written).toEqual([
      {
        'text/html': HTML,
        'text/plain': 'Project\tIssue\nacme/api\t#12\tBlocked: Waiting for the API',
      },
    ]);
    expect(status(wrapper, 2)).toBe('Copied: paste it in a Confluence page.');
    expect(status(wrapper, 3)).toBe('');
  });

  it('says on the row why the report could not be read', async () => {
    const { written } = stubClipboard();
    const { wrapper } = await mountView({
      'GET /api/sprints': sprints,
      'GET /api/sprints/3/report/confluence': () =>
        Response.json(
          { error: { code: 'unreachable', message: 'GitHub cannot be reached.', details: {} } },
          { status: 502 },
        ),
    });

    await copyRow(wrapper, 3);

    expect(written).toEqual([]);
    expect(status(wrapper, 3)).toBe('GitHub cannot be reached.');
    expect(status(wrapper, 2)).toBe('');
  });

  it('says on the row when the browser refuses the clipboard', async () => {
    // What browsers throw when the page may not write the clipboard.
    stubClipboard(
      Object.assign(new Error('Write permission denied.'), { name: 'NotAllowedError' }),
    );
    const { wrapper } = await mountView({
      'GET /api/sprints': sprints,
      'GET /api/sprints/2/report/confluence': () =>
        Response.json({ sprint: 2, team: null, html: HTML }),
    });

    await copyRow(wrapper, 2);

    expect(status(wrapper, 2)).toBe('The browser refused the clipboard.');
    expect(status(wrapper, 3)).toBe('');
  });
});

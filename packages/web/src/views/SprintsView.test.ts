import { flushPromises, mount } from '@vue/test-utils';
import { describe, expect, it } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '../router.js';
import { fakeApi, type FakeRoutes } from '../testing/fake-api.js';
import { API, WEB, refusal, sprint } from '../testing/sprints.js';
import SprintsView from './SprintsView.vue';

async function mountView(routes: FakeRoutes) {
  const api = fakeApi(routes);
  const router = createAppRouter(createMemoryHistory());
  await router.push('/sprints');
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
      '/sprints/2',
      '/sprints/2/report',
    ]);
    // One request: the server sums the story points, no report is read per sprint.
    expect(api.requests).toEqual(['GET /api/sprints']);
    expect(queries).toEqual(['?totals=true']);
  });

  it('offers to close the active sprint, and not to start one', async () => {
    const { wrapper } = await mountView({
      'GET /api/sprints': list([sprint(3, 'active', totals(0, null))]),
    });

    const close = wrapper.get('[data-testid="sprint-close-link"]');
    expect(close.text()).toBe('Close Sprint 3');
    expect(close.attributes('href')).toBe('/sprints/close');
    expect(wrapper.find('[data-testid="sprint-start-link"]').exists()).toBe(false);
  });

  it('offers to start a sprint when every sprint is closed', async () => {
    const { wrapper } = await mountView({
      'GET /api/sprints': list([sprint(2, 'closed', totals(0, 0))]),
    });

    expect(wrapper.get('[data-testid="sprint-start-link"]').attributes('href')).toBe(
      '/backlog?plan=1',
    );
    expect(wrapper.find('[data-testid="sprint-close-link"]').exists()).toBe(false);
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
    // The mixed sprint is the highest one with an open milestone: it is the one to close.
    expect(wrapper.get('[data-testid="sprint-close-link"]').text()).toBe('Close Sprint 4');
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

  it('explains an empty history and offers to start the first sprint', async () => {
    const { wrapper } = await mountView({ 'GET /api/sprints': list([]) });

    expect(wrapper.get('[data-testid="sprints-empty"]').text()).toContain('No sprint yet');
    expect(wrapper.find('[data-testid="sprint-start-link"]').exists()).toBe(true);
  });

  it('shows why the sprints cannot be read', async () => {
    const { wrapper } = await mountView({
      'GET /api/sprints': () => refusal('forge-error', 'The forge answered 500.', 502),
    });

    expect(wrapper.get('[role="alert"]').text()).toContain('The sprints cannot be read.');
    expect(wrapper.find('[data-testid="sprint-start-link"]').exists()).toBe(false);
  });
});

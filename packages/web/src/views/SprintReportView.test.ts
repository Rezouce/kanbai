import { flushPromises, mount } from '@vue/test-utils';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { createMemoryHistory } from 'vue-router';
import { createAppRouter } from '../router.js';
import { fakeApi, type FakeRoutes } from '../testing/fake-api.js';
import { WEB, activeRow, closedRow, report, sprint } from '../testing/sprints.js';
import SprintReportView from './SprintReportView.vue';

const LIST = () =>
  Response.json({
    sprints: [sprint(3, 'active'), sprint(2, 'closed')],
    warnings: [],
    repoWarnings: [],
  });

async function mountView(path: string, routes: FakeRoutes) {
  const reportUrls: URL[] = [];
  const api = fakeApi({
    'GET /api/sprints': LIST,
    ...Object.fromEntries(
      Object.entries(routes).map(([key, answer]) => [
        key,
        (request: Request) => {
          reportUrls.push(new URL(request.url));
          return answer(request);
        },
      ]),
    ),
  });
  const router = createAppRouter(createMemoryHistory());
  await router.push(path);
  const wrapper = mount(SprintReportView, { global: { plugins: [router], provide: api.provide } });
  await flushPromises();
  return { wrapper, router, reportUrls };
}

type Wrapper = Awaited<ReturnType<typeof mountView>>['wrapper'];

/** The cells of each body row, as text. */
const cells = (wrapper: Wrapper) =>
  wrapper
    .findAll('[data-testid="report-row"]')
    .map((row) => row.findAll('td').map((cell) => cell.text()));

const params = (url: URL | undefined) => [...(url?.searchParams.entries() ?? [])];

const COLUMNS = [
  'Repository',
  'Issue',
  'Title',
  'Type',
  'Assignee',
  'Status at start',
  'Status at end',
  'Expected status',
  'Comments',
];

describe('SprintReportView', () => {
  it('shows every report column of a closed sprint', async () => {
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': () =>
        Response.json(
          report(2, 'closed', [
            closedRow({
              comments: [
                { kind: 'blocked', text: 'Waiting for staging.', createdAt: null },
                { kind: 'closing', text: 'Estimate revised.', createdAt: null },
              ],
            }),
            closedRow({
              repo: WEB,
              number: 7,
              title: 'Drop the old table',
              type: 'migration',
              assignee: null,
              planned: false,
              statusAtStart: 'not-planned',
              statusAtEnd: 'abandoned',
              expectedStatus: 'not-planned',
              estimatedSpAtStart: null,
              plannedSp: null,
              doneSp: 0,
              remainingSp: 0,
              revisedTotal: 0,
              comments: [{ kind: 'abandoned', text: 'Duplicate of #42.', createdAt: null }],
            }),
          ]),
        ),
    });

    expect(wrapper.get('[data-testid="report-name"]').text()).toBe('Sprint 2 · meeting report');
    expect(wrapper.get('[data-testid="report-state"]').text()).toBe('Closed');
    expect(wrapper.get('[data-testid="report-dates"]').text()).toBe('2026-11-02 → 2026-11-16');
    expect(wrapper.findAll('[data-testid="report-column"]').map((th) => th.text())).toEqual(
      COLUMNS,
    );
    expect(cells(wrapper)).toEqual([
      [
        'acme/api',
        '#12',
        'Fix the login',
        'bugfix',
        'alice',
        'To do',
        'Done',
        'In progress',
        'Blocked: Waiting for staging.Closing: Estimate revised.',
      ],
      [
        'group/web',
        '#7',
        'Drop the old table',
        'migration',
        '-',
        'Not planned',
        'Abandoned',
        // A Not planned task expects nothing.
        '-',
        'Abandoned: Duplicate of #42.',
      ],
    ]);
    const issue = wrapper.get('[data-testid="report-row"] td:nth-child(2) a');
    expect(issue.attributes('href')).toBe('https://github.com/acme/api/issues/12');
    expect(wrapper.get('[data-testid="report-totals"]').text()).toContain('2 tasks');
    expect(wrapper.text()).not.toContain('Definition of Done');
  });

  it('names the repository with its host, and links the task with it, when two share a path', async () => {
    const LAB = { forge: 'gitlab', host: 'gitlab.com', path: 'acme/api' } as const;
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': () =>
        Response.json(
          report(2, 'closed', [closedRow(), closedRow({ repo: LAB }), closedRow({ repo: WEB })]),
        ),
    });

    expect(cells(wrapper).map((row) => row[0])).toEqual([
      'github.com/acme/api',
      'gitlab.com/acme/api',
      'group/web',
    ]);
    expect(
      wrapper
        .findAll('[data-testid="report-row"] td:nth-child(3) a')
        .map((a) => a.attributes('href')),
    ).toEqual([
      '/tasks/github.com/acme/api%2312',
      '/tasks/gitlab.com/acme/api%2312',
      '/tasks/gitlab.example.com/group/web%2312',
    ]);
  });

  it('shows `-` for the end values of the active sprint', async () => {
    const { wrapper } = await mountView('/sprints/3/report', {
      'GET /api/sprints/3/report': () =>
        Response.json(report(3, 'active', [activeRow({ expectedStatus: 'done' })])),
    });

    expect(wrapper.get('[data-testid="report-state"]').text()).toBe('Active');
    expect(wrapper.get('[data-testid="report-dates"]').text()).toBe('2026-11-02 → ongoing');
    expect(cells(wrapper)).toEqual([
      ['acme/api', '#12', 'Fix the login', 'bugfix', 'alice', 'To do', '-', 'Done', '-'],
    ]);
  });

  it('sorts the rows on the column clicked, and in reverse on a second click', async () => {
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': () =>
        Response.json(
          report(2, 'closed', [
            closedRow({ title: 'Beta' }),
            closedRow({ repo: WEB, number: 7, title: 'Alpha' }),
          ]),
        ),
    });
    const titles = () => cells(wrapper).map((row) => row[2]);
    expect(titles()).toEqual(['Beta', 'Alpha']);

    await wrapper.get('[data-testid="report-sort"][data-column="Title"]').trigger('click');
    expect(titles()).toEqual(['Alpha', 'Beta']);
    expect(wrapper.findAll('[data-testid="report-column"]')[2]?.attributes('aria-sort')).toBe(
      'ascending',
    );
    await wrapper.get('[data-testid="report-sort"][data-column="Title"]').trigger('click');
    expect(titles()).toEqual(['Beta', 'Alpha']);
  });

  it('sends the filters of the URL, and the ones chosen in the bar', async () => {
    const { wrapper, router, reportUrls } = await mountView(
      '/sprints/2/report?repo=gitlab.example.com/group/web&type=',
      {
        'GET /api/sprints/2/report': (request) => {
          const query = new URL(request.url).searchParams;
          const rows = [
            closedRow({ repo: WEB, number: 7, type: null, assignee: 'bob', statusAtEnd: 'done' }),
          ];
          return Response.json(
            report(2, 'closed', query.get('status') === 'in-progress' ? [] : rows),
          );
        },
      },
    );

    expect(params(reportUrls[0])).toEqual([
      ['repo', 'gitlab.example.com/group/web'],
      ['type', ''],
    ]);
    expect(cells(wrapper).map((row) => row[1])).toEqual(['#7']);
    expect(
      (wrapper.get('[data-testid="report-filter-type"]').element as HTMLSelectElement).value,
    ).toBe('');

    await wrapper.get('[data-testid="report-filter-status"]').setValue('in-progress');
    await flushPromises();

    expect(router.currentRoute.value.query).toEqual({
      repo: 'gitlab.example.com/group/web',
      type: '',
      status: 'in-progress',
    });
    expect(params(reportUrls.at(-1))).toEqual([
      ['repo', 'gitlab.example.com/group/web'],
      ['type', ''],
      ['status', 'in-progress'],
    ]);
    expect(wrapper.get('[data-testid="report-empty"]').text()).toContain(
      'No task matches the filters',
    );
    // The assignee seen before the status filter stays a choice.
    expect(
      wrapper.findAll('[data-testid="report-filter-assignee"] option').map((o) => o.text()),
    ).toEqual(['Everyone', 'Unassigned', 'bob']);

    await wrapper.get('[data-testid="report-filter-type"]').setValue('*');
    await flushPromises();
    expect(router.currentRoute.value.query).toEqual({
      repo: 'gitlab.example.com/group/web',
      status: 'in-progress',
    });
    expect(wrapper.get('[data-testid="report-sprint-link"]').attributes('href')).toBe(
      '/sprints/2?repo=gitlab.example.com/group/web&status=in-progress',
    );
  });

  it('shows the warnings of the sprint history above the table', async () => {
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': () =>
        Response.json(
          report(2, 'closed', [closedRow()], {
            warnings: [
              {
                code: 'summary-fallback',
                sprint: 2,
                task: { repo: WEB, number: 7 },
                reason: 'missing-comment',
                message:
                  'group/web#7 has no sprint 2 closing comment: its values come from the milestone summary.',
              },
            ],
          }),
        ),
    });

    const warning = wrapper.get('[data-testid="report-warnings"] [data-testid="warning"]');
    expect(warning.attributes('data-code')).toBe('summary-fallback');
    expect(wrapper.findAll('[data-testid="report-row"]')).toHaveLength(1);
  });
});

describe('SprintReportView, Copy for Confluence', () => {
  const HTML =
    '<table><tbody><tr><th>Project</th><th>Issue</th></tr><tr><td>acme/api</td><td><a href="https://github.com/acme/api/issues/12">#12</a></td><td><p><strong>Blocked:</strong> Waiting for<br />the API</p><p><strong>Closing:</strong> Done</p></td></tr></tbody></table>\n';

  /** A clipboard that keeps what is written, each type as text. */
  function stubClipboard(): { written: Record<string, string>[] } {
    const written: Record<string, string>[] = [];
    class FakeClipboardItem {
      constructor(readonly items: Record<string, Promise<Blob>>) {}
    }
    vi.stubGlobal('ClipboardItem', FakeClipboardItem);
    const write = vi.fn(async (items: FakeClipboardItem[]) => {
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

  const reportRoute = () =>
    Response.json(
      report(2, 'closed', [
        closedRow({ title: 'Beta' }),
        closedRow({ repo: WEB, number: 7, title: 'Alpha' }),
      ]),
    );

  it('copies the report as an HTML table, with the filters and the sort of the screen', async () => {
    const { written } = stubClipboard();
    const { wrapper, reportUrls } = await mountView('/sprints/2/report?status=done', {
      'GET /api/sprints/2/report': reportRoute,
      'GET /api/sprints/2/report/confluence': () =>
        Response.json({ sprint: 2, team: null, html: HTML }),
    });

    await wrapper.get('[data-testid="report-sort"][data-column="Title"]').trigger('click');
    await wrapper.get('[data-testid="report-sort"][data-column="Title"]').trigger('click');
    await wrapper.get('[data-testid="confluence-copy"]').trigger('click');
    await flushPromises();

    const exportUrl = reportUrls.find((url) => url.pathname.endsWith('/confluence'));
    expect(params(exportUrl)).toEqual([
      ['status', 'done'],
      ['sort', 'title'],
      ['order', 'desc'],
    ]);
    expect(written).toEqual([
      {
        'text/html': HTML,
        'text/plain': 'Project\tIssue\nacme/api\t#12\tBlocked: Waiting for the API Closing: Done',
      },
    ]);
    expect(wrapper.get('[data-testid="confluence-status"]').text()).toBe(
      'Copied: paste it in a Confluence page.',
    );
  });

  it('keeps the report order for a sort on a column the export does not have', async () => {
    stubClipboard();
    const { wrapper, reportUrls } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': reportRoute,
      'GET /api/sprints/2/report/confluence': () =>
        Response.json({ sprint: 2, team: null, html: HTML }),
    });

    await wrapper.get('[data-testid="report-sort"][data-column="Assignee"]').trigger('click');
    await wrapper.get('[data-testid="confluence-copy"]').trigger('click');
    await flushPromises();

    expect(params(reportUrls.find((url) => url.pathname.endsWith('/confluence')))).toEqual([]);
  });

  it('says why nothing was copied', async () => {
    stubClipboard();
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': reportRoute,
      'GET /api/sprints/2/report/confluence': () =>
        Response.json(
          { error: { code: 'unreachable', message: 'GitHub cannot be reached.', details: {} } },
          { status: 502 },
        ),
    });

    await wrapper.get('[data-testid="confluence-copy"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="confluence-status"]').text()).toBe(
      'GitHub cannot be reached.',
    );
  });

  it('says when the browser has no rich clipboard', async () => {
    stubClipboard();
    vi.stubGlobal('ClipboardItem', undefined);
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': reportRoute,
      'GET /api/sprints/2/report/confluence': () =>
        Response.json({ sprint: 2, team: null, html: HTML }),
    });

    await wrapper.get('[data-testid="confluence-copy"]').trigger('click');
    await flushPromises();
    expect(wrapper.get('[data-testid="confluence-status"]').text()).toBe(
      'The clipboard is not available in this browser.',
    );
  });

  it('cannot copy a report without rows', async () => {
    const { wrapper } = await mountView('/sprints/2/report', {
      'GET /api/sprints/2/report': () => Response.json(report(2, 'closed', [])),
    });
    expect(wrapper.get('[data-testid="confluence-copy"]').attributes('disabled')).toBeDefined();
  });
});

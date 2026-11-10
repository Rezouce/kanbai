import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from '../testing/fakeAccountBackend'
import { emptyTaskFilters } from '../api/taskFilters'
import { fetchMeetingReport } from '../api/sprints'
import { installClosedSprintBackend, meetingReport, meetingRow } from '../testing/fakeClosedSprintBackend'

/**
 * TASK 124: the team filter of the meeting view of a closed sprint is the team of the sprint,
 * computed by the API (sprint.team), never by the client from the current team of the tasks.
 *
 * Contract:
 * - the `team` values of the route query are sent as is, repeated, as `team` parameters of
 *   GET /api/sprints/{id}/meeting-report, alone when no other filter is active (exact URL);
 * - the sprint requested is the one of the route, whatever the team filter (filtering on team B
 *   never switches to another sprint);
 * - changing the team filter of the route reloads the report with the new `team` parameter;
 * - the rows shown are exactly the rows returned by the API: no client-side filtering on a team
 *   (a row has no team; a task moved to another team since stays listed when the API returns it);
 * - fetchMeetingReport(id, { teamIds }) sends `team` (not `teamId`, not `team[]`).
 */

const mounted: VueWrapper[] = []

function setup() {
  installAccountBackend({ selectedTeamId: BETA.id, teams: [ALPHA, BETA] })
  return installClosedSprintBackend({
    meetingReports: {
      12: meetingReport(12, [meetingRow(121, { title: 'Moved task' }), meetingRow(122, { title: 'Stayed task' })], {
        name: 'Sprint 12 - Alpha',
      }),
    },
  })
}

async function open(path: string) {
  const result = await mountApp(path)
  mounted.push(result.wrapper)
  await flushPromises()
  return result
}

function meetingUrls(calls: { method: string; url: string }[]): string[] {
  return calls.filter((call) => /^\/api\/sprints\/\d+\/meeting-report(\?|$)/.test(call.url)).map((call) => call.url)
}

function rowIds(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid^="meeting-row-"]').map((row) => row.attributes('data-testid') as string)
}

describe('team filter of the meeting view (TASK 124)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('sends the team of the route as the team parameter of the sprint of the route', async () => {
    const { calls } = setup()
    const { wrapper } = await open(`/sprints/12/meeting?team=${ALPHA.id}`)

    expect(meetingUrls(calls)).toEqual([`/api/sprints/12/meeting-report?team=${ALPHA.id}`])
    expect(wrapper.get('[data-testid="meeting-report-name"]').text()).toBe('Sprint 12 - Alpha')
    expect(rowIds(wrapper)).toEqual(['meeting-row-121', 'meeting-row-122'])
    expect(wrapper.get('[data-testid="meeting-row-121"]').text()).toContain('Moved task')
  })

  it('repeats the team parameter for several teams', async () => {
    const { calls } = setup()
    await open(`/sprints/12/meeting?team=${BETA.id}&team=${ALPHA.id}`)

    const urls = meetingUrls(calls)
    expect(urls).toHaveLength(1)
    expect(urls[0].split('?')[0]).toBe('/api/sprints/12/meeting-report')
    const query = new URLSearchParams(urls[0].split('?')[1] ?? '')
    expect(query.getAll('team')).toEqual([String(BETA.id), String(ALPHA.id)])
    expect([...query.keys()].every((key) => key === 'team')).toBe(true)
  })

  it('reloads the same sprint with the new team when the team filter changes', async () => {
    const { calls } = setup()
    const { wrapper, router } = await open(`/sprints/12/meeting?team=${ALPHA.id}`)

    await router.push(`/sprints/12/meeting?team=${BETA.id}`)
    await flushPromises()
    await vi.waitFor(() => expect(meetingUrls(calls)).toHaveLength(2))

    expect(meetingUrls(calls)).toEqual([
      `/api/sprints/12/meeting-report?team=${ALPHA.id}`,
      `/api/sprints/12/meeting-report?team=${BETA.id}`,
    ])
    expect(wrapper.get('[data-testid="meeting-report-name"]').text()).toBe('Sprint 12 - Alpha')
    expect(calls.every((call) => call.method === 'GET')).toBe(true)
  })

  it('shows only what the API returns for the team (no client-side team filtering)', async () => {
    installAccountBackend({ selectedTeamId: BETA.id, teams: [ALPHA, BETA] })
    const { calls } = installClosedSprintBackend({
      meetingReports: { 12: meetingReport(12, [], { name: 'Sprint 12 - Alpha' }) },
    })
    const { wrapper } = await open(`/sprints/12/meeting?team=${BETA.id}`)

    expect(meetingUrls(calls)).toEqual([`/api/sprints/12/meeting-report?team=${BETA.id}`])
    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(true)
    expect(rowIds(wrapper)).toEqual([])
  })

  it('fetchMeetingReport sends the team ids as repeated team parameters', async () => {
    const fetchMock = vi.fn().mockResolvedValue({ ok: true, status: 200, json: async () => ({ sprint: { id: 9 }, rows: [] }) })
    vi.stubGlobal('fetch', fetchMock)

    await fetchMeetingReport(9, { ...emptyTaskFilters(), teamIds: [1] })
    await fetchMeetingReport(9, { ...emptyTaskFilters(), teamIds: [2, 1] })

    expect(fetchMock.mock.calls.map(([url]) => url)).toEqual([
      '/api/sprints/9/meeting-report?team=1',
      '/api/sprints/9/meeting-report?team=2&team=1',
    ])
  })
})

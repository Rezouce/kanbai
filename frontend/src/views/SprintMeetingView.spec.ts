import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from '../testing/fakeAccountBackend'
import {
  closedSprintSummary,
  installClosedSprintBackend,
  meetingReport,
  meetingRow,
  type FakeClosedSprintBackend,
} from '../testing/fakeClosedSprintBackend'

/**
 * TASK 104: the manager meeting view of a closed sprint is routed and reachable from the closed
 * sprints list. Fake API: src/testing/fakeClosedSprintBackend.ts (GET /api/teams/{id}/closed-sprints,
 * GET /api/sprints/{id}/meeting-report) on top of fakeAccountBackend.
 *
 * Contract:
 * - route `/sprints/:id/meeting` (name `sprint-meeting`), view `data-testid="view-sprint-meeting"`,
 *   which loads fetchMeetingReport(id, filters) and renders it with the existing
 *   MeetingReportView component (`meeting-report`, `meeting-report-name`, `meeting-row-<id>`);
 * - the active filters are the route query, with the API names, repeated (project, type, assignee,
 *   team, status): they are passed as is to GET /api/sprints/{id}/meeting-report; no query, no
 *   filter (the request has no query string). The closed sprints view links to the meeting view
 *   with its own active filters in that query (TASK 103), none today;
 * - changing the sprint id (or the filters) of the route reloads the report: the view always
 *   represents the selected sprint;
 * - each row of the closed sprints list (`closed-sprint-row-<id>`) has a link
 *   `closed-sprint-meeting-<id>`, an <a> whose href is `/sprints/<id>/meeting` (RouterLink);
 * - failed load (404 unknown sprint, 409 sprint still active): the API message in a [role="alert"]
 *   and no `meeting-report`;
 * - read only: only GET requests.
 */

const mounted: VueWrapper[] = []

function setup(overrides: Partial<FakeClosedSprintBackend> = {}) {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  return installClosedSprintBackend({
    lists: { [ALPHA.id]: [closedSprintSummary(12, { name: 'Sprint 12 - Release' }), closedSprintSummary(11, { name: 'Sprint 11 - Core' })] },
    meetingReports: {
      12: meetingReport(12, [meetingRow(121, { title: 'Release task' }), meetingRow(122, { title: 'Added task', statusAtStart: 'not_planned', expectedStatus: 'not_planned', addedAfterStart: true })], {
        name: 'Sprint 12 - Release',
      }),
      11: meetingReport(11, [meetingRow(111, { title: 'Core task' })], { name: 'Sprint 11 - Core' }),
    },
    ...overrides,
  })
}

async function open(path: string) {
  const result = await mountApp(path)
  mounted.push(result.wrapper)
  await flushPromises()
  return result
}

function meetingCalls(calls: { method: string; url: string }[], sprintId: number) {
  return calls.filter((call) => call.url.split('?')[0] === `/api/sprints/${sprintId}/meeting-report`)
}

function rowIds(wrapper: VueWrapper): string[] {
  return wrapper.findAll('[data-testid^="meeting-row-"]').map((row) => row.attributes('data-testid') as string)
}

describe('manager meeting view routing (TASK 104)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('is reachable from the closed sprints list', async () => {
    const { calls } = setup()
    const { wrapper, router } = await open('/sprints/closed')

    const link = wrapper.get('[data-testid="closed-sprint-row-12"] [data-testid="closed-sprint-meeting-12"]')
    expect(link.element.tagName).toBe('A')
    expect(link.attributes('href')).toBe('/sprints/12/meeting')
    expect(wrapper.get('[data-testid="closed-sprint-meeting-11"]').attributes('href')).toBe('/sprints/11/meeting')

    await link.trigger('click')
    await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/sprints/12/meeting'))
    await flushPromises()

    expect(router.currentRoute.value.name).toBe('sprint-meeting')
    expect(wrapper.find('[data-testid="view-sprint-meeting"]').exists()).toBe(true)
    expect(wrapper.get('[data-testid="meeting-report-name"]').text()).toBe('Sprint 12 - Release')
    expect(rowIds(wrapper)).toEqual(['meeting-row-121', 'meeting-row-122'])
    expect(meetingCalls(calls, 12).map((call) => call.url)).toEqual(['/api/sprints/12/meeting-report'])
  })

  it('opens directly on the URL of the sprint and shows Not planned for an added task', async () => {
    const { calls } = setup()
    const { wrapper } = await open('/sprints/12/meeting')

    expect(wrapper.get('[data-testid="view-sprint-meeting"] [data-testid="meeting-report-name"]').text()).toBe('Sprint 12 - Release')
    expect(wrapper.get('[data-testid="meeting-row-122"]').text()).toContain('Not planned')
    expect(wrapper.text()).not.toContain('not_planned')
    expect(calls.every((call) => call.method === 'GET')).toBe(true)
  })

  it('applies the active filters of the route to the request', async () => {
    const { calls } = setup()
    await open('/sprints/12/meeting?project=30&project=31&status=done&assignee=4')

    const requests = meetingCalls(calls, 12)
    expect(requests).toHaveLength(1)
    const query = new URLSearchParams(requests[0].url.split('?')[1] ?? '')
    expect(query.getAll('project')).toEqual(['30', '31'])
    expect(query.getAll('status')).toEqual(['done'])
    expect(query.getAll('assignee')).toEqual(['4'])
    expect(query.getAll('type')).toEqual([])
    expect(query.getAll('team')).toEqual([])
  })

  it('follows the selected sprint and the filters when the route changes', async () => {
    const { calls } = setup()
    const { wrapper, router } = await open('/sprints/12/meeting')
    expect(wrapper.get('[data-testid="meeting-report-name"]').text()).toBe('Sprint 12 - Release')

    await router.push('/sprints/11/meeting')
    await flushPromises()
    await vi.waitFor(() => expect(wrapper.get('[data-testid="meeting-report-name"]').text()).toBe('Sprint 11 - Core'))
    expect(rowIds(wrapper)).toEqual(['meeting-row-111'])
    expect(meetingCalls(calls, 11)).toHaveLength(1)

    await router.push('/sprints/11/meeting?type=50')
    await flushPromises()
    await vi.waitFor(() => expect(meetingCalls(calls, 11)).toHaveLength(2))
    expect(new URLSearchParams(meetingCalls(calls, 11)[1].url.split('?')[1] ?? '').getAll('type')).toEqual(['50'])
  })

  it('shows the API message when the sprint is unknown or still active', async () => {
    setup({ activeSprintIds: [13] })
    const { wrapper, router } = await open('/sprints/99/meeting')

    expect(wrapper.get('[data-testid="view-sprint-meeting"] [role="alert"]').text()).toContain('Sprint not found.')
    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(false)

    await router.push('/sprints/13/meeting')
    await flushPromises()
    await vi.waitFor(() => expect(wrapper.get('[data-testid="view-sprint-meeting"] [role="alert"]').text()).toContain('The sprint is still active.'))
    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(false)
  })
})

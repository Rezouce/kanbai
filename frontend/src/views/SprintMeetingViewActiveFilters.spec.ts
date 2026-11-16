import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from '../testing/fakeAccountBackend'
import { installClosedSprintBackend, meetingReport, meetingRow } from '../testing/fakeClosedSprintBackend'

/**
 * TASK 158: the meeting view shows the filters it applies, and ignores invalid query values.
 *
 * Contract:
 * - with at least one valid filter in the route query, `meeting-active-filters` lists them: each
 *   value by its name when the view knows it (project, type and assignee names of the report rows,
 *   the status labels To do / In progress / Done), else by its id; next to it, the link
 *   `meeting-clear-filters` (an <a>, RouterLink) leads to the same sprint without any query ("voir
 *   sans filtre"), which reloads the full report;
 * - without a filter, no `meeting-active-filters` nor `meeting-clear-filters`;
 * - a project / type / assignee / team value that is not a positive integer, or an unknown status,
 *   is ignored: it is neither sent to GET /api/sprints/{id}/meeting-report (whose 422 would hide
 *   the report) nor listed as active.
 */

const mounted: VueWrapper[] = []

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA, BETA] })
  return installClosedSprintBackend({
    meetingReports: {
      12: meetingReport(
        12,
        [
          meetingRow(121, { title: 'Release task', project: { id: 30, name: 'Kanbai project' }, statusAtEnd: 'done' }),
          meetingRow(122, { title: 'Other task', project: { id: 31, name: 'Website' } }),
        ],
        { name: 'Sprint 12 - Release' },
      ),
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

describe('active filters of the meeting view (TASK 158)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('lists the active filters by name', async () => {
    setup()
    const { wrapper } = await open('/sprints/12/meeting?project=30&status=done')

    const active = wrapper.get('[data-testid="view-sprint-meeting"] [data-testid="meeting-active-filters"]')
    expect(active.text()).toContain('Kanbai project')
    expect(active.text()).toContain('Done')
    expect(active.text()).not.toContain('Website')
    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(true)
  })

  it('lists a value the view cannot name by its id', async () => {
    setup()
    const { wrapper } = await open('/sprints/12/meeting?type=777')

    expect(wrapper.get('[data-testid="meeting-active-filters"]').text()).toContain('777')
  })

  it('links to the same sprint without filter', async () => {
    const { calls } = setup()
    const { wrapper, router } = await open('/sprints/12/meeting?project=30&status=done')

    const link = wrapper.get('[data-testid="meeting-clear-filters"]')
    expect(link.element.tagName).toBe('A')
    expect(link.attributes('href')).toBe('/sprints/12/meeting')

    await link.trigger('click')
    await flushPromises()

    expect(router.currentRoute.value.fullPath).toBe('/sprints/12/meeting')
    expect(meetingUrls(calls).at(-1)).toBe('/api/sprints/12/meeting-report')
    expect(wrapper.find('[data-testid="meeting-active-filters"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="meeting-clear-filters"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(true)
  })

  it('shows neither the list nor the link without filter', async () => {
    setup()
    const { wrapper } = await open('/sprints/12/meeting')

    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="meeting-active-filters"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="meeting-clear-filters"]').exists()).toBe(false)
  })

  it('ignores a non-numeric project: no 422, the full report is shown', async () => {
    const { calls } = setup()
    const { wrapper } = await open('/sprints/12/meeting?project=abc')

    expect(meetingUrls(calls)).toEqual(['/api/sprints/12/meeting-report'])
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="meeting-report"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="meeting-active-filters"]').exists()).toBe(false)
  })

  it('keeps the valid values next to invalid ones', async () => {
    const { calls } = setup()
    const { wrapper } = await open('/sprints/12/meeting?project=abc&project=30&type=1.5&assignee=-2&team=0&status=bogus&status=todo')

    expect(meetingUrls(calls)).toEqual(['/api/sprints/12/meeting-report?project=30&status=todo'])
    expect(wrapper.find('[role="alert"]').exists()).toBe(false)
    const active = wrapper.get('[data-testid="meeting-active-filters"]')
    expect(active.text()).toContain('Kanbai project')
    expect(active.text()).toContain('To do')
    expect(active.text()).not.toContain('abc')
    expect(active.text()).not.toContain('bogus')
  })
})

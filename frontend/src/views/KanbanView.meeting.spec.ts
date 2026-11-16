import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { ALPHA, installAccountBackend } from '../testing/fakeAccountBackend'
import { installKanbanBackend, kanbanItem } from '../testing/fakeKanbanBackend'
import { installClosedSprintBackend, meetingReport, meetingRow } from '../testing/fakeClosedSprintBackend'
import { emptyTaskFilters, sessionViewFilters } from '../api/taskFilters'

/**
 * TASK 156: the meeting view is available for the active sprint and reachable from the Kanban.
 *
 * Contract:
 * - when the Kanban shows an active sprint, it has a link `kanban-meeting-link` (« Vue réunion »,
 *   an <a> rendered by RouterLink) to `/sprints/<active sprint id>/meeting`, carrying the active
 *   filters of the Kanban in the query with the API names, repeated (project, type, assignee, team,
 *   status), as the closed sprints view does; no link when the team has no active sprint;
 * - following it opens the meeting view, which requests GET /api/sprints/{id}/meeting-report with
 *   those filters;
 * - the report of an active sprint has endedAt null and, for the tasks, statusAtEnd, done,
 *   revisedRemaining and revisedTotal null: they are shown as « - », never as « null ».
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }
const KANBAI = { id: 30, name: 'Kanbai' }

const mounted: VueWrapper[] = []

function setup() {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  installKanbanBackend({
    boards: {
      [ALPHA.id]: {
        team: ALPHA,
        sprint: SPRINT,
        items: [kanbanItem(10, { title: 'Write the specs', team: ALPHA, status: 'in_progress', backlogPosition: 0, project: KANBAI })],
      },
    },
  })
  return installClosedSprintBackend({
    meetingReports: {
      12: meetingReport(
        12,
        [
          meetingRow(121, {
            title: 'Write the specs',
            statusAtEnd: null,
            storyPoints: { planned: 3, initialTotal: 5, done: null, revisedRemaining: null, revisedTotal: null },
          }),
        ],
        { name: 'Sprint 3', endedAt: null },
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

describe('Kanban link to the meeting view (TASK 156)', () => {
  beforeEach(() => {
    localStorage.clear()
    sessionStorage.clear()
  })

  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
    sessionStorage.clear()
  })

  it('links to the meeting view of the active sprint without filters', async () => {
    setup()
    const { wrapper } = await open('/kanban')

    const link = wrapper.get('[data-testid="view-kanban"] [data-testid="kanban-meeting-link"]')
    expect(link.element.tagName).toBe('A')
    expect(link.text()).toContain('Vue réunion')
    expect(link.attributes('href')).toBe('/sprints/12/meeting')
  })

  it('opens the meeting view with the active filters of the Kanban', async () => {
    sessionViewFilters.set('kanban', { ...emptyTaskFilters(), projectIds: [30, 31], assigneeIds: [4], statuses: ['in_progress'] })
    const { calls } = setup()
    const { wrapper, router } = await open('/kanban')

    const link = wrapper.get('[data-testid="kanban-meeting-link"]')
    const href = new URL(link.attributes('href') as string, 'http://localhost')
    expect(href.pathname).toBe('/sprints/12/meeting')
    expect(href.searchParams.getAll('project')).toEqual(['30', '31'])
    expect(href.searchParams.getAll('assignee')).toEqual(['4'])
    expect(href.searchParams.getAll('status')).toEqual(['in_progress'])

    await link.trigger('click')
    await vi.waitFor(() => expect(router.currentRoute.value.name).toBe('sprint-meeting'))
    await flushPromises()

    expect(router.currentRoute.value.path).toBe('/sprints/12/meeting')
    const requests = calls.filter((call) => call.url.split('?')[0] === '/api/sprints/12/meeting-report')
    expect(requests).toHaveLength(1)
    const query = new URLSearchParams(requests[0].url.split('?')[1] ?? '')
    expect(query.getAll('project')).toEqual(['30', '31'])
    expect(query.getAll('assignee')).toEqual(['4'])
    expect(query.getAll('status')).toEqual(['in_progress'])
    expect(query.getAll('type')).toEqual([])

    const row = wrapper.get('[data-testid="meeting-row-121"]')
    expect(row.text()).toContain('Write the specs')
    expect(wrapper.get('[data-testid="meeting-report"]').text()).not.toContain('null')
  })

  it('has no link when the team has no active sprint', async () => {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: null, items: [] } } })
    const { wrapper } = await open('/kanban')

    expect(wrapper.find('[data-testid="kanban-no-sprint"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="kanban-meeting-link"]').exists()).toBe(false)
  })
})

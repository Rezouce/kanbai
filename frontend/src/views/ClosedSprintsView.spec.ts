import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { ALPHA, BETA, installAccountBackend } from '../testing/fakeAccountBackend'
import {
  closedSprintDetail,
  closedSprintItem,
  closedSprintSummary,
  closingComment,
  installClosedSprintBackend,
  type FakeClosedSprintBackend,
} from '../testing/fakeClosedSprintBackend'
import { installTaskBackend, taskDetail } from '../testing/fakeTaskBackend'

/**
 * TASK 102: consultation of the closed sprints from the navigation (« Sprints clôturés »,
 * /sprints/closed, ClosedSprintsView.vue). Fake API: src/testing/fakeClosedSprintBackend.ts
 * (GET /api/teams/{id}/closed-sprints, GET /api/sprints/{id}) on top of fakeAccountBackend.
 *
 * DOM contract (inside data-testid="view-closed-sprints"):
 * - the view lists the closed sprints of the team selected in the header (injected
 *   SELECTED_TEAM_ID_KEY, like the backlog) with fetchClosedSprints(teamId): one row
 *   `closed-sprint-row-<sprintId>` per sprint, in the API order (most recently closed first),
 *   showing the sprint name; changing the team in the header reloads the list (and closes an
 *   opened sprint of the previous team);
 * - no team selected: `closed-sprints-no-team` and no request; no closed sprint:
 *   `closed-sprints-empty`; failed load: the API message in a [role="alert"];
 * - each row has a control `closed-sprint-open-<sprintId>` (button or link) that loads
 *   GET /api/sprints/{id} (fetchClosedSprint) and shows it with the existing ClosedSprintView
 *   component (`closed-sprint`, `closed-sprint-name`, `closed-sprint-item-<taskId>`,
 *   item-status-start/-end, item-planned, item-done, item-remaining, item-not-planned,
 *   item-archived, item-closing-comment, see components/sprint/ClosedSprintView.spec.ts);
 *   failed load: the API message in a [role="alert"];
 * - NEW in ClosedSprintView: the initial and revised story points of each occurrence,
 *   `item-initial-<taskId>` (occurrence.initialTotalStoryPoints) and `item-revised-<taskId>`
 *   (occurrence.revisedTotalStoryPoints), "-" when null;
 * - NEW in ClosedSprintView: each task row links to its detail, an <a href="/tasks/<taskId>">
 *   (RouterLink to { name: 'task-detail' }), archived tasks included;
 * - read only: nothing reopens or modifies a sprint (no reopen control, only GET requests).
 */

const mounted: VueWrapper[] = []

function setup(selectedTeamId: number | null, overrides: Partial<FakeClosedSprintBackend> = {}) {
  installAccountBackend({ selectedTeamId, teams: [ALPHA, BETA] })
  return installClosedSprintBackend(overrides)
}

async function openClosedSprints(): Promise<VueWrapper> {
  const { wrapper } = await mountApp('/sprints/closed')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

function view(wrapper: VueWrapper) {
  return wrapper.get('[data-testid="view-closed-sprints"]')
}

function rowIds(wrapper: VueWrapper): string[] {
  return view(wrapper)
    .findAll('[data-testid^="closed-sprint-row-"]')
    .map((row) => row.attributes('data-testid') as string)
}

async function openSprint(wrapper: VueWrapper, sprintId: number): Promise<void> {
  await view(wrapper).get(`[data-testid="closed-sprint-open-${sprintId}"]`).trigger('click')
  await flushPromises()
  await vi.waitFor(() => expect(wrapper.find('[data-testid="closed-sprint"]').exists()).toBe(true))
}

const ALPHA_SPRINTS = [
  closedSprintSummary(12, { name: 'Sprint 12 - Release' }),
  closedSprintSummary(11, { name: 'Sprint 11 - Core', endedAt: '2026-10-13T08:00:00.000+00:00' }),
]

const SPRINT_12 = closedSprintDetail(
  12,
  [
    closedSprintItem(5, {
      task: { title: 'Finished task', status: 'done' },
      occurrence: {
        statusAtStart: 'todo',
        statusAtEnd: 'done',
        plannedStoryPoints: 3,
        initialTotalStoryPoints: 3,
        doneStoryPoints: 3,
        revisedRemainingStoryPoints: 0,
        revisedTotalStoryPoints: 3,
      },
      closingComment: closingComment(900, 'Delivered on time.'),
    }),
    closedSprintItem(6, {
      task: { title: 'Unfinished task', status: 'in_progress' },
      occurrence: {
        addedAfterStart: true,
        statusAtStart: null,
        statusAtEnd: 'in_progress',
        plannedStoryPoints: null,
        initialTotalStoryPoints: 8,
        doneStoryPoints: 2,
        revisedRemainingStoryPoints: 9,
        revisedTotalStoryPoints: 11,
      },
      closingComment: closingComment(901, 'Harder than expected, 9 points left.'),
    }),
    closedSprintItem(7, {
      task: { title: 'Archived task', status: 'todo' },
      archive: { archivedAt: '2026-10-29T08:00:00.000+00:00', archivedBy: { id: 1, name: 'Alice', avatar: null }, comment: 'No longer needed.' },
      occurrence: { statusAtStart: 'todo', statusAtEnd: 'todo', initialTotalStoryPoints: 2, revisedTotalStoryPoints: null },
    }),
  ],
  { name: 'Sprint 12 - Release' },
)

describe('closed sprints consultation (TASK 102)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  describe('list of the closed sprints', () => {
    it('is reached from the navigation and lists the closed sprints of the selected team', async () => {
      const { calls } = setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS } })
      const { wrapper, router } = await mountApp('/backlog')
      mounted.push(wrapper)
      await flushPromises()

      await wrapper.get('[data-testid="nav-closed-sprints"]').trigger('click')
      await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/sprints/closed'))
      await flushPromises()

      expect(calls.filter((call) => call.method === 'GET' && call.url.split('?')[0] === `/api/teams/${ALPHA.id}/closed-sprints`)).toHaveLength(1)
      expect(rowIds(wrapper)).toEqual(['closed-sprint-row-12', 'closed-sprint-row-11'])
      expect(view(wrapper).get('[data-testid="closed-sprint-row-12"]').text()).toContain('Sprint 12 - Release')
      expect(view(wrapper).get('[data-testid="closed-sprint-row-11"]').text()).toContain('Sprint 11 - Core')
    })

    it('says so when no team is selected, without any request', async () => {
      const { calls } = setup(null, { lists: { [ALPHA.id]: ALPHA_SPRINTS } })

      const wrapper = await openClosedSprints()

      expect(view(wrapper).find('[data-testid="closed-sprints-no-team"]').exists()).toBe(true)
      expect(rowIds(wrapper)).toEqual([])
      expect(calls).toHaveLength(0)
    })

    it('says so when the team has no closed sprint', async () => {
      setup(BETA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS } })

      const wrapper = await openClosedSprints()

      expect(view(wrapper).find('[data-testid="closed-sprints-empty"]').exists()).toBe(true)
      expect(rowIds(wrapper)).toEqual([])
    })

    it('shows the API message when the list cannot be loaded', async () => {
      setup(ALPHA.id, { listFailures: { [ALPHA.id]: { status: 500, error: 'Closed sprints unavailable.' } } })

      const wrapper = await openClosedSprints()

      expect(view(wrapper).get('[role="alert"]').text()).toContain('Closed sprints unavailable.')
      expect(rowIds(wrapper)).toEqual([])
    })

    it('reloads the list when another team is selected in the header', async () => {
      const { calls } = setup(ALPHA.id, {
        lists: { [ALPHA.id]: ALPHA_SPRINTS, [BETA.id]: [closedSprintSummary(21, { name: 'Beta sprint 21' })] },
        sprints: { 12: SPRINT_12 },
      })
      const wrapper = await openClosedSprints()
      await openSprint(wrapper, 12)

      await wrapper.get('[data-testid="team-switcher"]').setValue(String(BETA.id))
      await flushPromises()

      await vi.waitFor(() => expect(rowIds(wrapper)).toEqual(['closed-sprint-row-21']))
      expect(view(wrapper).get('[data-testid="closed-sprint-row-21"]').text()).toContain('Beta sprint 21')
      expect(calls.some((call) => call.url.split('?')[0] === `/api/teams/${BETA.id}/closed-sprints`)).toBe(true)
      expect(wrapper.find('[data-testid="closed-sprint"]').exists()).toBe(false)
    })
  })

  describe('opening a closed sprint', () => {
    it('loads the sprint and shows its tasks in the API order', async () => {
      const { calls } = setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS }, sprints: { 12: SPRINT_12 } })
      const wrapper = await openClosedSprints()

      await openSprint(wrapper, 12)

      expect(calls.filter((call) => call.method === 'GET' && call.url.split('?')[0] === '/api/sprints/12')).toHaveLength(1)
      const sprint = wrapper.get('[data-testid="closed-sprint"]')
      expect(sprint.get('[data-testid="closed-sprint-name"]').text()).toContain('Sprint 12 - Release')
      expect(sprint.findAll('[data-testid^="closed-sprint-item-"]').map((row) => row.attributes('data-testid'))).toEqual([
        'closed-sprint-item-5',
        'closed-sprint-item-6',
        'closed-sprint-item-7',
      ])
      expect(sprint.get('[data-testid="closed-sprint-item-5"]').text()).toContain('Finished task')
      expect(sprint.get('[data-testid="closed-sprint-item-6"]').text()).toContain('Unfinished task')
    })

    it('shows the data of each occurrence: statuses, initial and revised story points', async () => {
      setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS }, sprints: { 12: SPRINT_12 } })
      const wrapper = await openClosedSprints()

      await openSprint(wrapper, 12)

      const sprint = wrapper.get('[data-testid="closed-sprint"]')
      expect(sprint.get('[data-testid="item-status-start-5"]').text()).toContain('To do')
      expect(sprint.get('[data-testid="item-status-end-5"]').text()).toContain('Done')
      expect(sprint.get('[data-testid="item-initial-5"]').text()).toContain('3')

      expect(sprint.get('[data-testid="item-status-start-6"]').text()).toContain('-')
      expect(sprint.get('[data-testid="item-status-end-6"]').text()).toContain('In progress')
      expect(sprint.get('[data-testid="item-initial-6"]').text()).toContain('8')
      expect(sprint.get('[data-testid="item-revised-6"]').text()).toContain('11')
      expect(sprint.get('[data-testid="item-done-6"]').text()).toContain('2')
      expect(sprint.get('[data-testid="item-remaining-6"]').text()).toContain('9')
      expect(sprint.find('[data-testid="item-not-planned-6"]').exists()).toBe(true)
      expect(sprint.find('[data-testid="item-not-planned-5"]').exists()).toBe(false)

      expect(sprint.get('[data-testid="item-revised-7"]').text()).toContain('-')
    })

    it('shows the closing comments of the tasks', async () => {
      setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS }, sprints: { 12: SPRINT_12 } })
      const wrapper = await openClosedSprints()

      await openSprint(wrapper, 12)

      const sprint = wrapper.get('[data-testid="closed-sprint"]')
      expect(sprint.get('[data-testid="item-closing-comment-5"]').text()).toContain('Delivered on time.')
      expect(sprint.get('[data-testid="item-closing-comment-6"]').text()).toContain('Harder than expected, 9 points left.')
      expect(sprint.find('[data-testid="item-closing-comment-7"]').exists()).toBe(false)
    })

    it('keeps the archived tasks consultable in the sprint', async () => {
      setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS }, sprints: { 12: SPRINT_12 } })
      const wrapper = await openClosedSprints()

      await openSprint(wrapper, 12)

      const archived = wrapper.get('[data-testid="closed-sprint-item-7"]')
      expect(archived.text()).toContain('Archived task')
      expect(archived.get('[data-testid="item-archived-7"]').text()).toContain('No longer needed.')
      expect(archived.get('[data-testid="item-status-end-7"]').text()).toContain('To do')
      expect(archived.find('a[href="/tasks/7"]').exists()).toBe(true)
    })

    it('opens the detail of a task of the sprint', async () => {
      setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS }, sprints: { 12: SPRINT_12 } })
      installTaskBackend({ details: { 6: taskDetail(6, { title: 'Unfinished task' }) } })
      const { wrapper, router } = await mountApp('/sprints/closed')
      mounted.push(wrapper)
      await flushPromises()
      await openSprint(wrapper, 12)

      await wrapper.get('[data-testid="closed-sprint-item-6"] a[href="/tasks/6"]').trigger('click')
      await vi.waitFor(() => expect(router.currentRoute.value.path).toBe('/tasks/6'))
      await flushPromises()

      expect(wrapper.get('[data-testid="task-detail-title"]').text()).toBe('Unfinished task')
    })

    it('shows the API message when the sprint cannot be loaded', async () => {
      setup(ALPHA.id, { lists: { [ALPHA.id]: [closedSprintSummary(13)] } })
      const wrapper = await openClosedSprints()

      await view(wrapper).get('[data-testid="closed-sprint-open-13"]').trigger('click')
      await flushPromises()

      expect(view(wrapper).get('[role="alert"]').text()).toContain('Sprint not found.')
      expect(wrapper.find('[data-testid="closed-sprint"]').exists()).toBe(false)
    })
  })

  describe('read only', () => {
    it('offers no way to reopen or modify a sprint', async () => {
      const { calls } = setup(ALPHA.id, { lists: { [ALPHA.id]: ALPHA_SPRINTS }, sprints: { 12: SPRINT_12 } })
      const wrapper = await openClosedSprints()
      await openSprint(wrapper, 12)

      const section = view(wrapper)
      expect(section.text()).not.toMatch(/rouvrir|réouvr|reopen|réactiv/i)
      const controls = section.findAll('button, a, [role="button"]')
      for (const control of controls) {
        expect(control.text()).not.toMatch(/rouvrir|réouvr|reopen|réactiv|modifier|supprimer|démarrer|clôturer/i)
      }
      const sprint = wrapper.get('[data-testid="closed-sprint"]')
      expect(sprint.findAll('button, input, textarea, select, form')).toHaveLength(0)

      for (const control of section.findAll('button')) {
        await control.trigger('click')
        await flushPromises()
      }
      expect(calls.every((call) => call.method === 'GET')).toBe(true)
    })
  })
})

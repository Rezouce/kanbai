import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, mount, type VueWrapper } from '@vue/test-utils'
import { ref, type Ref } from 'vue'
import KanbanView from './KanbanView.vue'
import { SELECTED_TEAM_ID_KEY } from '../api/account'
import { emptyTaskFilters, type TaskFilters } from '../api/taskFilters'
import { installKanbanBackend, kanbanItem, type FakeKanbanBackend } from '../testing/fakeKanbanBackend'

/**
 * TASK 096: Kanban screen of the selected team and its active sprint (/kanban, KanbanView.vue).
 * Rendering of the columns and the cards, filters, no drag-and-drop. Fake API:
 * src/testing/fakeKanbanBackend.ts (GET /api/teams/{id}/kanban, TASK 039 contract), read through
 * fetchKanban() of src/api/kanban.ts.
 *
 * The view loads the Kanban of the team selected in the header (the ref provided under
 * SELECTED_TEAM_ID_KEY by App.vue), reloads it when that team changes, and loads nothing when no
 * team is selected.
 *
 * Filters (the controls themselves are TASK 103): the view takes an optional prop
 * `filters: Partial<TaskFilters>` (src/api/taskFilters.ts) and sends it to fetchKanban() as the
 * repeated query parameters project, type, assignee, team, status; changing the prop reloads the
 * Kanban. The board shown is the one the API answers (the filters restrict the items, never the
 * columns nor the order).
 *
 * DOM contract (inside data-testid="view-kanban"):
 * - `kanban-sprint`: the name of the active sprint;
 * - `kanban-no-sprint`: message shown when the team has no active sprint (sprint null), with no card;
 * - exactly three `kanban-column`, in this order, with `data-status` = todo, in_progress, done and
 *   a `kanban-column-title` "To do", "In progress", "Done", shown even when empty; no "Blocked"
 *   column (a blocked task stays in the column of its status);
 * - one `kanban-card` per item (data-task-id), inside the column of its status, in the order of
 *   the API (the backlog order), with:
 *   `kanban-card-title`, `kanban-card-project` (project name), `kanban-card-type` (type name),
 *   one `kanban-card-assignee` per assignee (name, in the API order), `kanban-card-story-points`
 *   (the value; absent or without any digit when null), `kanban-card-ready` ("Ready for work")
 *   only when readyForWork, `kanban-card-blocked` ("Blocked") only when blocked;
 * - no drag-and-drop: no element of the view is draggable, and drag events on a card send no
 *   request (the Kanban is read only, status changes are the actions of TASK 097);
 * - an API failure is shown with role="alert" (the API message).
 */

const ALPHA = { id: 1, name: 'Équipe Alpha', archived: false }
const BETA = { id: 2, name: 'Équipe Beta', archived: false }
const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }
const BETA_SPRINT = { id: 13, number: 1, name: 'Sprint Beta 1', startedAt: '2026-10-21T08:00:00.000+00:00' }

const KANBAI = { id: 30, name: 'Kanbai' }
const WEBSITE = { id: 31, name: 'Website' }
const FEATURE = { id: 50, name: 'Feature' }
const BUG = { id: 51, name: 'Bug' }
const ALICE = { id: 1, name: 'Alice', avatar: null }
const CAROL = { id: 3, name: 'Carol', avatar: null }

function alphaItems() {
  return [
    kanbanItem(10, { title: 'Write the specs', team: ALPHA, status: 'todo', backlogPosition: 2, project: KANBAI, type: FEATURE }),
    kanbanItem(11, {
      title: 'Fix the login',
      team: ALPHA,
      status: 'in_progress',
      backlogPosition: 5,
      project: WEBSITE,
      type: BUG,
      assignees: [ALICE, CAROL],
      storyPoints: 5,
    }),
    kanbanItem(12, { title: 'Ship the release', team: ALPHA, status: 'done', backlogPosition: 1, project: KANBAI, type: FEATURE }),
    kanbanItem(13, { title: 'Blocked work', team: ALPHA, status: 'in_progress', backlogPosition: 3, blocked: true, project: KANBAI, type: BUG }),
  ]
}

function setup(overrides: Partial<FakeKanbanBackend> = {}) {
  return installKanbanBackend({
    boards: {
      [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: alphaItems() },
      [BETA.id]: {
        team: BETA,
        sprint: BETA_SPRINT,
        items: [kanbanItem(20, { title: 'Beta task', team: BETA, status: 'todo', backlogPosition: 0 })],
      },
    },
    ...overrides,
  })
}

const mounted: VueWrapper[] = []

async function mountKanban(
  teamId: number | null = ALPHA.id,
  filters?: Partial<TaskFilters>,
): Promise<{ wrapper: VueWrapper; selectedTeamId: Ref<number | null> }> {
  const selectedTeamId = ref<number | null>(teamId)
  const wrapper = mount(KanbanView, {
    props: filters === undefined ? {} : { filters },
    global: { provide: { [SELECTED_TEAM_ID_KEY]: selectedTeamId } },
  })
  mounted.push(wrapper)
  await flushPromises()
  return { wrapper, selectedTeamId }
}

function columns(wrapper: VueWrapper) {
  return wrapper.findAll('[data-testid="view-kanban"] [data-testid="kanban-column"]')
}

function column(wrapper: VueWrapper, status: string) {
  const found = columns(wrapper).find((c) => c.attributes('data-status') === status)
  expect(found, `column ${status}`).toBeDefined()
  return found!
}

function cardIds(wrapper: VueWrapper, status: string): number[] {
  return column(wrapper, status)
    .findAll('[data-testid="kanban-card"]')
    .map((card) => Number(card.attributes('data-task-id')))
}

function card(wrapper: VueWrapper, id: number) {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`)
}

function kanbanQuery(url: string): URLSearchParams {
  return new URL(url, 'http://localhost').searchParams
}

describe('KanbanView (TASK 096)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
  })

  describe('columns', () => {
    it('loads the Kanban of the selected team', async () => {
      const { calls } = setup()

      await mountKanban(ALPHA.id)

      expect(calls.map((call) => [call.method, call.url.split('?')[0]])).toEqual([['GET', '/api/teams/1/kanban']])
    })

    it('renders exactly three fixed columns To do, In progress, Done, in this order', async () => {
      setup()

      const { wrapper } = await mountKanban()

      expect(columns(wrapper).map((c) => c.attributes('data-status'))).toEqual(['todo', 'in_progress', 'done'])
      expect(columns(wrapper).map((c) => c.get('[data-testid="kanban-column-title"]').text().trim())).toEqual([
        'To do',
        'In progress',
        'Done',
      ])
    })

    it('has no Blocked column: a blocked task stays in the column of its status', async () => {
      setup()

      const { wrapper } = await mountKanban()

      expect(wrapper.get('[data-testid="view-kanban"]').findAll('[data-testid="kanban-column-title"]').map((t) => t.text().trim())).not.toContain('Blocked')
      expect(cardIds(wrapper, 'in_progress')).toContain(13)
    })

    it('shows the three columns even when they are empty', async () => {
      setup({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: [] } } })

      const { wrapper } = await mountKanban()

      expect(columns(wrapper)).toHaveLength(3)
      expect(wrapper.findAll('[data-testid="kanban-card"]')).toHaveLength(0)
      expect(wrapper.find('[data-testid="kanban-no-sprint"]').exists()).toBe(false)
    })

    it('puts each task in the column of its status, Done included', async () => {
      setup()

      const { wrapper } = await mountKanban()

      expect(cardIds(wrapper, 'todo')).toEqual([10])
      expect(cardIds(wrapper, 'in_progress').sort()).toEqual([11, 13])
      expect(cardIds(wrapper, 'done')).toEqual([12])
    })

    it('keeps the backlog order of the API inside a column', async () => {
      setup({
        boards: {
          [ALPHA.id]: {
            team: ALPHA,
            sprint: SPRINT,
            items: [
              kanbanItem(40, { title: 'A first by id, last in backlog', status: 'todo', backlogPosition: 9 }),
              kanbanItem(41, { title: 'Z top of the backlog', status: 'todo', backlogPosition: -2 }),
              kanbanItem(42, { title: 'M middle', status: 'todo', backlogPosition: 4 }),
            ],
          },
        },
      })

      const { wrapper } = await mountKanban()

      expect(cardIds(wrapper, 'todo')).toEqual([41, 42, 40])
    })

    it('shows the active sprint name', async () => {
      setup()

      const { wrapper } = await mountKanban()

      expect(wrapper.get('[data-testid="kanban-sprint"]').text()).toContain('Sprint 3')
    })

    it('says so when the team has no active sprint, with no card', async () => {
      setup({ boards: { [ALPHA.id]: { team: ALPHA, sprint: null, items: alphaItems() } } })

      const { wrapper } = await mountKanban()

      expect(wrapper.find('[data-testid="view-kanban"] [data-testid="kanban-no-sprint"]').exists()).toBe(true)
      expect(wrapper.get('[data-testid="kanban-no-sprint"]').text().trim()).not.toBe('')
      expect(wrapper.findAll('[data-testid="kanban-card"]')).toHaveLength(0)
    })

    it('loads nothing when no team is selected', async () => {
      const { calls } = setup()

      const { wrapper } = await mountKanban(null)

      expect(calls).toHaveLength(0)
      expect(wrapper.findAll('[data-testid="kanban-card"]')).toHaveLength(0)
    })

    it('reloads the Kanban of the newly selected team', async () => {
      const { calls } = setup()
      const { wrapper, selectedTeamId } = await mountKanban(ALPHA.id)

      selectedTeamId.value = BETA.id
      await flushPromises()

      expect(calls.map((call) => call.url.split('?')[0])).toEqual(['/api/teams/1/kanban', '/api/teams/2/kanban'])
      expect(wrapper.findAll('[data-testid="kanban-card"]').map((c) => Number(c.attributes('data-task-id')))).toEqual([20])
      expect(wrapper.get('[data-testid="kanban-sprint"]').text()).toContain('Sprint Beta 1')
    })

    it('shows the API message when the Kanban cannot be loaded', async () => {
      setup({ refusal: { status: 500, error: 'Kanban unavailable.' } })

      const { wrapper } = await mountKanban()

      expect(wrapper.get('[data-testid="view-kanban"] [role="alert"]').text()).toContain('Kanban unavailable.')
    })
  })

  describe('cards', () => {
    it('shows the title, project, type, assignees and story points', async () => {
      setup()

      const { wrapper } = await mountKanban()

      const fix = card(wrapper, 11)
      expect(fix.get('[data-testid="kanban-card-title"]').text()).toContain('Fix the login')
      expect(fix.get('[data-testid="kanban-card-project"]').text()).toContain('Website')
      expect(fix.get('[data-testid="kanban-card-type"]').text()).toContain('Bug')
      expect(fix.findAll('[data-testid="kanban-card-assignee"] [data-testid="developer-badge-name"]').map((a) => a.text().trim())).toEqual(['Alice', 'Carol'])
      expect(fix.get('[data-testid="kanban-card-story-points"]').text()).toContain('5')
    })

    it('shows no assignee and no story point value when there are none', async () => {
      setup({
        boards: {
          [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: [kanbanItem(10, { status: 'todo', assignees: [], storyPoints: null })] },
        },
      })

      const { wrapper } = await mountKanban()

      const task = card(wrapper, 10)
      expect(task.findAll('[data-testid="kanban-card-assignee"]')).toHaveLength(0)
      const points = task.find('[data-testid="kanban-card-story-points"]')
      if (points.exists()) {
        expect(points.text()).not.toMatch(/\d/)
      }
    })

    it('shows the Ready for work tag only on a ready task and the Blocked tag only on a blocked task', async () => {
      setup({
        boards: {
          [ALPHA.id]: {
            team: ALPHA,
            sprint: SPRINT,
            items: [
              kanbanItem(10, { status: 'todo', backlogPosition: 0, readyForWork: true }),
              kanbanItem(11, { status: 'in_progress', backlogPosition: 1, blocked: true }),
              kanbanItem(12, { status: 'todo', backlogPosition: 2 }),
            ],
          },
        },
      })

      const { wrapper } = await mountKanban()

      expect(card(wrapper, 10).get('[data-testid="kanban-card-ready"]').text()).toContain('Prête pour le travail')
      expect(card(wrapper, 10).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
      expect(card(wrapper, 11).get('[data-testid="kanban-card-blocked"]').text()).toContain('Bloquée')
      expect(card(wrapper, 11).find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
      expect(card(wrapper, 12).find('[data-testid="kanban-card-ready"]').exists()).toBe(false)
      expect(card(wrapper, 12).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
    })
  })

  describe('no drag-and-drop', () => {
    it('has no draggable element', async () => {
      setup()

      const { wrapper } = await mountKanban()

      expect(wrapper.findAll('[data-testid="kanban-card"]').length).toBeGreaterThan(0)
      expect(wrapper.findAll('[draggable="true"]')).toHaveLength(0)
    })

    it('sends no request and keeps the order when a card is dragged onto another column', async () => {
      const { calls } = setup()
      const { wrapper } = await mountKanban()
      const sent = vi.mocked(globalThis.fetch).mock.calls.length

      await card(wrapper, 10).trigger('dragstart')
      await column(wrapper, 'done').trigger('dragover')
      await column(wrapper, 'done').trigger('drop')
      await card(wrapper, 10).trigger('dragend')
      await flushPromises()

      expect(vi.mocked(globalThis.fetch).mock.calls.length).toBe(sent)
      expect(calls.every((call) => call.method === 'GET')).toBe(true)
      expect(cardIds(wrapper, 'todo')).toEqual([10])
      expect(cardIds(wrapper, 'done')).toEqual([12])
    })
  })

  describe('filters', () => {
    it('sends no query parameter when no filter is set', async () => {
      const { calls } = setup()

      await mountKanban(ALPHA.id, emptyTaskFilters())

      expect(calls).toHaveLength(1)
      expect(calls[0].url).toBe('/api/teams/1/kanban')
    })

    it('sends the filters as repeated query parameters and shows the filtered board', async () => {
      const { calls } = setup()

      const { wrapper } = await mountKanban(ALPHA.id, { ...emptyTaskFilters(), projectIds: [KANBAI.id], statuses: ['todo', 'done'] })

      expect(calls).toHaveLength(1)
      const query = kanbanQuery(calls[0].url)
      expect(query.getAll('project')).toEqual(['30'])
      expect(query.getAll('status')).toEqual(['todo', 'done'])
      expect(columns(wrapper).map((c) => c.attributes('data-status'))).toEqual(['todo', 'in_progress', 'done'])
      expect(cardIds(wrapper, 'todo')).toEqual([10])
      expect(cardIds(wrapper, 'in_progress')).toEqual([])
      expect(cardIds(wrapper, 'done')).toEqual([12])
    })

    it('reloads the Kanban when the filters change', async () => {
      const { calls } = setup()
      const { wrapper } = await mountKanban(ALPHA.id, emptyTaskFilters())

      await wrapper.setProps({ filters: { ...emptyTaskFilters(), assigneeIds: [ALICE.id], typeIds: [BUG.id] } })
      await flushPromises()

      expect(calls).toHaveLength(2)
      const query = kanbanQuery(calls[1].url)
      expect(query.getAll('assignee')).toEqual(['1'])
      expect(query.getAll('type')).toEqual(['51'])
      expect(wrapper.findAll('[data-testid="kanban-card"]').map((c) => Number(c.attributes('data-task-id')))).toEqual([11])
    })
  })
})

import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import TaskHistory from './TaskHistory.vue'

/**
 * TASK 056: TaskHistory.vue, read-only history of a task.
 *
 * - Prop: history (the body of GET /api/tasks/{id}/history, type TaskHistory of api/tasks.ts).
 * - [data-testid="task-history-archived"] only when the task is archived (with its archive comment).
 * - [data-testid="task-history-empty"] only when the task took part in no sprint.
 * - One row [data-testid="task-history-sprint-<sprintId>"] per sprint, in the given order, showing
 *   the sprint name, and for the participation:
 *   [data-testid="history-status-start-<sprintId>"] / [data-testid="history-status-end-<sprintId>"]
 *   (status at start / end), [data-testid="history-initial-<sprintId>"] (initial total story
 *   points), [data-testid="history-revised-<sprintId>"] (revised total story points),
 *   [data-testid="history-not-planned-<sprintId>"] only when added after the start,
 *   [data-testid="history-active-<sprintId>"] only while the sprint is running (endedAt null),
 *   [data-testid="history-closing-comment-<sprintId>"] only with a closing comment (its plain text,
 *   the content being a TipTap document),
 *   [data-testid="history-sprint-blockage-<sprintId>-<blockageId>"] per blockage of the participation.
 * - One row [data-testid="task-history-blockage-<blockageId>"] per blockage of the task, in the
 *   given order, showing its comment and the name of who blocked;
 *   [data-testid="blockage-unblocked-<blockageId>"] only once unblocked (name of who unblocked).
 * - Read only: no button, no input.
 */

const doc = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

const alice = { id: 1, name: 'Alice', avatar: null }
const bob = { id: 2, name: 'Bob', avatar: null }

const blockage = (id: number, comment: string, unblocked: boolean) => ({
  id,
  comment,
  blockedAt: '2026-10-14T08:00:00.000+00:00',
  blockedBy: alice,
  unblockedAt: unblocked ? '2026-10-15T08:00:00.000+00:00' : null,
  unblockedBy: unblocked ? bob : null,
})

const entry = (sprintId: number, name: string, overrides: Record<string, unknown> = {}) => ({
  sprint: {
    id: sprintId,
    number: sprintId,
    name,
    team: { id: 3, name: 'Core', archived: false },
    startedAt: '2026-10-13T08:00:00.000+00:00',
    endedAt: '2026-10-27T08:00:00.000+00:00' as string | null,
  },
  occurrence: {
    id: sprintId * 10,
    addedAfterStart: false,
    addedAt: '2026-10-13T08:00:00.000+00:00',
    statusAtStart: 'todo' as string | null,
    statusAtEnd: 'in_progress' as string | null,
    plannedStoryPoints: 3 as number | null,
    initialTotalStoryPoints: 5,
    expectedStatus: 'in_progress',
    typeAtEntry: { id: 1, name: 'Feature' },
    doneStoryPoints: 2 as number | null,
    revisedRemainingStoryPoints: 4 as number | null,
    revisedTotalStoryPoints: 6 as number | null,
  },
  closingComment: null as unknown,
  blockages: [] as unknown[],
  ...overrides,
})

const history = (sprints: unknown[], blockages: unknown[] = [], archive: unknown = null) => ({
  task: { id: 7, title: 'My task', status: 'in_progress' },
  archive,
  sprints,
  blockages,
})

describe('TaskHistory', () => {
  it('shows the sprints in the given order', () => {
    const wrapper = mount(TaskHistory, {
      props: { history: history([entry(5, 'Sprint 5 - Core'), entry(2, 'Sprint 2 - Core')]) as never },
    })

    const rows = wrapper.findAll('[data-testid^="task-history-sprint-"]')
    expect(rows.map((row) => row.attributes('data-testid'))).toEqual(['task-history-sprint-5', 'task-history-sprint-2'])
    expect(rows[0].text()).toContain('Sprint 5 - Core')
    expect(wrapper.find('[data-testid="task-history-empty"]').exists()).toBe(false)
  })

  it('shows the data of each participation', () => {
    const wrapper = mount(TaskHistory, { props: { history: history([entry(5, 'Sprint 5')]) as never } })

    expect(wrapper.get('[data-testid="history-status-start-5"]').text()).toContain('To do')
    expect(wrapper.get('[data-testid="history-status-end-5"]').text()).toContain('In progress')
    expect(wrapper.get('[data-testid="history-initial-5"]').text()).toContain('5')
    expect(wrapper.get('[data-testid="history-revised-5"]').text()).toContain('6')
    expect(wrapper.find('[data-testid="history-not-planned-5"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="history-active-5"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="history-closing-comment-5"]').exists()).toBe(false)
  })

  it('marks the running sprint and the tasks added during a sprint', () => {
    const running = entry(8, 'Sprint 8')
    running.sprint = { ...running.sprint, endedAt: null }
    running.occurrence = {
      ...running.occurrence,
      addedAfterStart: true,
      statusAtStart: null,
      statusAtEnd: null,
      plannedStoryPoints: null,
      expectedStatus: 'not_planned',
      doneStoryPoints: null,
      revisedRemainingStoryPoints: null,
      revisedTotalStoryPoints: null,
    }
    const wrapper = mount(TaskHistory, { props: { history: history([running]) as never } })

    expect(wrapper.find('[data-testid="history-active-8"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="history-not-planned-8"]').exists()).toBe(true)
  })

  it('shows the closing comment as plain text', () => {
    const wrapper = mount(TaskHistory, {
      props: { history: history([entry(5, 'Sprint 5', { closingComment: { id: 4, content: doc('Re-estimated') } })]) as never },
    })

    expect(wrapper.get('[data-testid="history-closing-comment-5"]').text()).toContain('Re-estimated')
  })

  it('shows the blockages of the task and of each participation', () => {
    const during = blockage(11, 'Waiting for the API', true)
    const after = blockage(12, 'After the sprint', false)
    const wrapper = mount(TaskHistory, {
      props: { history: history([entry(5, 'Sprint 5', { blockages: [during] })], [during, after]) as never },
    })

    const rows = wrapper.findAll('[data-testid^="task-history-blockage-"]')
    expect(rows.map((row) => row.attributes('data-testid'))).toEqual(['task-history-blockage-11', 'task-history-blockage-12'])
    expect(rows[0].text()).toContain('Waiting for the API')
    expect(rows[0].text()).toContain('Alice')
    expect(wrapper.get('[data-testid="blockage-unblocked-11"]').text()).toContain('Bob')
    expect(wrapper.find('[data-testid="blockage-unblocked-12"]').exists()).toBe(false)
    expect(wrapper.get('[data-testid="history-sprint-blockage-5-11"]').text()).toContain('Waiting for the API')
    expect(wrapper.find('[data-testid="history-sprint-blockage-5-12"]').exists()).toBe(false)
  })

  it('shows an archived task with its archive comment', () => {
    const wrapper = mount(TaskHistory, {
      props: {
        history: history([entry(5, 'Sprint 5')], [], {
          archivedAt: '2026-10-28T08:00:00.000+00:00',
          archivedBy: alice,
          comment: 'Not needed anymore',
        }) as never,
      },
    })

    expect(wrapper.get('[data-testid="task-history-archived"]').text()).toContain('Not needed anymore')
    expect(wrapper.find('[data-testid="task-history-sprint-5"]').exists()).toBe(true)
  })

  it('says when the task took part in no sprint', () => {
    const wrapper = mount(TaskHistory, { props: { history: history([]) as never } })

    expect(wrapper.find('[data-testid="task-history-empty"]').exists()).toBe(true)
    expect(wrapper.find('[data-testid="task-history-archived"]').exists()).toBe(false)
  })

  it('is read only', () => {
    const wrapper = mount(TaskHistory, {
      props: { history: history([entry(5, 'Sprint 5')], [blockage(11, 'X', false)]) as never },
    })

    expect(wrapper.find('button').exists()).toBe(false)
    expect(wrapper.find('input').exists()).toBe(false)
    expect(wrapper.find('textarea').exists()).toBe(false)
  })
})

describe('TaskHistory: type at entry (TASK 168)', () => {
  it('shows the type the task had when it entered each sprint', () => {
    const first = entry(5, 'Sprint 5')
    first.occurrence.typeAtEntry = { id: 7, name: 'Bugfix' }
    const second = entry(6, 'Sprint 6')
    second.occurrence.typeAtEntry = { id: 2, name: 'Feature' }
    const wrapper = mount(TaskHistory, { props: { history: history([first, second]) as never } })

    expect(wrapper.get('[data-testid="history-type-5"]').text()).toContain('Bugfix')
    expect(wrapper.get('[data-testid="history-type-6"]').text()).toContain('Feature')
    expect(wrapper.get('[data-testid="history-type-6"]').text()).not.toContain('Bugfix')
  })
})

/**
 * Seen in the demo video after the « cartes riches » redesign: the facts of a participation were
 * sibling <span>s with no separation, rendered glued together (« Type à l'entrée : FeatureDébut :
 * To doFin : In progress… »). Each fact is now an item of a [class~="task-history__facts"] list,
 * shown as a theme pill, so that they are laid out and announced one by one.
 */
describe('TaskHistory layout of the participation facts', () => {
  const FACTS = ['type', 'status-start', 'status-end', 'expected-status', 'planned', 'done', 'remaining', 'initial', 'revised']

  it('renders each fact as a separate pill of the facts list', () => {
    const wrapper = mount(TaskHistory, { props: { history: history([entry(5, 'Sprint 5 - Core')]) as never } })

    const list = wrapper.get('[data-testid="task-history-sprint-5"] .task-history__facts')
    expect(list.element.tagName).toBe('UL')
    for (const fact of FACTS) {
      const item = wrapper.get(`[data-testid="history-${fact}-5"]`)
      expect(item.element.tagName).toBe('LI')
      expect(item.element.parentElement).toBe(list.element)
      expect(item.classes()).toContain('pill')
    }
    expect(list.findAll('li')).toHaveLength(FACTS.length)
  })

  it('keeps the dates of the sprint apart from its name', () => {
    const wrapper = mount(TaskHistory, { props: { history: history([entry(5, 'Sprint 5 - Core')]) as never } })

    const head = wrapper.get('[data-testid="task-history-sprint-5"] .task-history__head')
    expect(head.text()).toContain('Sprint 5 - Core')
    expect(head.find('.task-history__dates').exists()).toBe(true)
    expect(head.get('.task-history__dates').text()).toMatch(/^\d{2}\/\d{2}\/\d{4} \d{2}:\d{2} - \d{2}\/\d{2}\/\d{4} \d{2}:\d{2}$/)
  })
})

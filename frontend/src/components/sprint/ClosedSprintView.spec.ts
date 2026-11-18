import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import ClosedSprintView from './ClosedSprintView.vue'

/**
 * TASK 055: ClosedSprintView.vue, read-only view of a closed sprint.
 *
 * - Prop: sprint (the body of GET /api/sprints/{id}, type ClosedSprintDetail of api/sprints.ts).
 * - [data-testid="closed-sprint-name"] shows the sprint name.
 * - One row [data-testid="closed-sprint-item-<taskId>"] per item, in the given order, showing the
 *   task title, and for the participation:
 *   [data-testid="item-status-start-<taskId>"] / [data-testid="item-status-end-<taskId>"] (status
 *   at start / end), [data-testid="item-planned-<taskId>"] (planned story points),
 *   [data-testid="item-done-<taskId>"] (done story points),
 *   [data-testid="item-remaining-<taskId>"] (revised remaining story points),
 *   [data-testid="item-not-planned-<taskId>"] only when added after the start,
 *   [data-testid="item-archived-<taskId>"] only when the task is archived (with its archive
 *   comment), [data-testid="item-closing-comment-<taskId>"] only with a closing comment (its plain
 *   text, the content being a TipTap document).
 * - Read only: no button, no input (nothing reopens the sprint).
 */

const doc = (text: string) => ({ type: 'doc', content: [{ type: 'paragraph', content: [{ type: 'text', text }] }] })

const item = (taskId: number, title: string, overrides: Record<string, unknown> = {}) => ({
  task: { id: taskId, title, status: 'in_progress' },
  atClosing: { title, project: { id: 30, name: 'Kanbai project' }, assignees: [] },
  archive: null,
  occurrence: {
    id: taskId * 10,
    addedAfterStart: false,
    addedAt: '2026-10-13T08:00:00.000+00:00',
    statusAtStart: 'todo' as string | null,
    statusAtEnd: 'in_progress',
    plannedStoryPoints: 3 as number | null,
    initialTotalStoryPoints: 5,
    expectedStatus: 'in_progress',
    typeAtEntry: { id: 1, name: 'Feature' },
    doneStoryPoints: 2,
    revisedRemainingStoryPoints: 4,
    revisedTotalStoryPoints: 6,
  },
  closingComment: null,
  ...overrides,
})

const sprint = (items: unknown[]) => ({
  id: 9,
  number: 2,
  name: 'Sprint 2 - Core',
  team: { id: 3, name: 'Core', archived: false },
  startedAt: '2026-10-13T08:00:00.000+00:00',
  endedAt: '2026-10-27T08:00:00.000+00:00',
  items,
})

describe('ClosedSprintView', () => {
  it('shows the sprint and its tasks in the given order', () => {
    const wrapper = mount(ClosedSprintView, {
      props: { sprint: sprint([item(5, 'Second'), item(2, 'First')]) as never },
    })

    expect(wrapper.get('[data-testid="closed-sprint-name"]').text()).toContain('Sprint 2 - Core')
    const rows = wrapper.findAll('[data-testid^="closed-sprint-item-"]')
    expect(rows.map((row) => row.attributes('data-testid'))).toEqual(['closed-sprint-item-5', 'closed-sprint-item-2'])
    expect(rows[0].text()).toContain('Second')
  })

  it('shows the data of the participation', () => {
    const wrapper = mount(ClosedSprintView, { props: { sprint: sprint([item(5, 'Task')]) as never } })

    expect(wrapper.get('[data-testid="item-status-start-5"]').text()).toContain('To do')
    expect(wrapper.get('[data-testid="item-status-end-5"]').text()).toContain('In progress')
    expect(wrapper.get('[data-testid="item-planned-5"]').text()).toContain('3')
    expect(wrapper.get('[data-testid="item-done-5"]').text()).toContain('2')
    expect(wrapper.get('[data-testid="item-remaining-5"]').text()).toContain('4')
    expect(wrapper.find('[data-testid="item-not-planned-5"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="item-archived-5"]').exists()).toBe(false)
    expect(wrapper.find('[data-testid="item-closing-comment-5"]').exists()).toBe(false)
  })

  it('marks the tasks added during the sprint', () => {
    const added = item(7, 'Added')
    added.occurrence = { ...added.occurrence, addedAfterStart: true, statusAtStart: null, plannedStoryPoints: null, expectedStatus: 'not_planned' }
    const wrapper = mount(ClosedSprintView, { props: { sprint: sprint([added]) as never } })

    expect(wrapper.find('[data-testid="item-not-planned-7"]').exists()).toBe(true)
  })

  it('shows the archived tasks with their archive comment', () => {
    const wrapper = mount(ClosedSprintView, {
      props: {
        sprint: sprint([
          item(5, 'Archived', {
            archive: { archivedAt: '2026-10-28T08:00:00.000+00:00', archivedBy: { id: 1, name: 'Alice', avatar: null }, comment: 'Not needed anymore' },
          }),
        ]) as never,
      },
    })

    expect(wrapper.get('[data-testid="item-archived-5"]').text()).toContain('Not needed anymore')
    expect(wrapper.get('[data-testid="closed-sprint-item-5"]').text()).toContain('Archivée')
  })

  it('shows the closing comment as plain text', () => {
    const wrapper = mount(ClosedSprintView, {
      props: { sprint: sprint([item(5, 'Task', { closingComment: { id: 4, content: doc('Harder than expected') } })]) as never },
    })

    expect(wrapper.get('[data-testid="item-closing-comment-5"]').text()).toContain('Harder than expected')
  })

  it('is read only', () => {
    const wrapper = mount(ClosedSprintView, { props: { sprint: sprint([item(5, 'Task')]) as never } })

    expect(wrapper.find('button').exists()).toBe(false)
    expect(wrapper.find('input').exists()).toBe(false)
    expect(wrapper.find('textarea').exists()).toBe(false)
  })
})

describe('ClosedSprintView: type at entry (TASK 168)', () => {
  it('shows the type the task had when it entered the sprint, not its current type', () => {
    const changed = item(5, 'Task', {
      task: { id: 5, title: 'Task', status: 'done', type: { id: 2, name: 'Feature' } },
    })
    ;(changed.occurrence as Record<string, unknown>).typeAtEntry = { id: 7, name: 'Bugfix' }
    const wrapper = mount(ClosedSprintView, { props: { sprint: sprint([changed]) as never } })

    const type = wrapper.get('[data-testid="item-type-5"]').text()
    expect(type).toContain('Bugfix')
    expect(type).not.toContain('Feature')
  })
})

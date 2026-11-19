import { describe, expect, it } from 'vitest'
import { mount, type VueWrapper } from '@vue/test-utils'
import TaskFilterBar from './TaskFilterBar.vue'
import { emptyTaskFilters, type TaskFilters } from '../../api/taskFilters'

/**
 * TASK 103: reusable filter bar of the backlog, the Kanban and the closed sprints
 * (components/task/TaskFilterBar.vue). Presentational: it holds no state of its own.
 *
 * Props:
 * - `modelValue: TaskFilters` (src/api/taskFilters.ts), the current filters of the view;
 * - `options: { projects, types, assignees, teams }`, each a list of {id, name}: the choices
 *   offered (the statuses are fixed: todo "To do", in_progress "In progress", done "Done").
 * Emits `update:modelValue` with the NEW filters (toggleFilterValue: values in the order selected,
 * values of one filter ORed, filters ANDed); it never mutates the object it received.
 *
 * DOM contract (inside data-testid="task-filter-bar"):
 * - one group per filter: `task-filter-group-project`, `-type`, `-assignee`, `-team`, `-status`;
 * - one checkbox per choice: `task-filter-project-<id>`, `task-filter-type-<id>`,
 *   `task-filter-assignee-<id>`, `task-filter-team-<id>`, `task-filter-status-<status>`, labelled
 *   by the choice name (status: "To do", "In progress", "Done"), checked when the value is in the
 *   filters;
 * - `task-filter-reset`: emits the empty filters; disabled when no filter is active.
 */

const OPTIONS = {
  projects: [
    { id: 30, name: 'Kanbai' },
    { id: 31, name: 'Website' },
  ],
  types: [
    { id: 50, name: 'Feature' },
    { id: 51, name: 'Bug' },
  ],
  assignees: [
    { id: 7, name: 'Alice Martin' },
    { id: 8, name: 'Carol Durand' },
  ],
  teams: [
    { id: 1, name: 'Équipe Alpha' },
    { id: 2, name: 'Équipe Beta' },
  ],
}

function mountBar(modelValue: TaskFilters = emptyTaskFilters()): VueWrapper {
  return mount(TaskFilterBar, { props: { modelValue, options: OPTIONS } })
}

function box(wrapper: VueWrapper, testId: string) {
  return wrapper.get(`[data-testid="task-filter-bar"] [data-testid="${testId}"]`)
}

function emitted(wrapper: VueWrapper): TaskFilters[] {
  return (wrapper.emitted('update:modelValue') ?? []).map((args) => args[0] as TaskFilters)
}

/** Clicks a checkbox, then feeds the emitted filters back as the new modelValue (v-model). */
async function toggle(wrapper: VueWrapper, testId: string): Promise<TaskFilters> {
  await box(wrapper, testId).trigger('click')
  const next = emitted(wrapper).at(-1)
  expect(next, `update:modelValue after ${testId}`).toBeDefined()
  await wrapper.setProps({ modelValue: next })
  return next!
}

describe('TaskFilterBar without team choices (TASK 157)', () => {
  it('hides the team filter when the options carry no team list', () => {
    const { teams: _teams, ...withoutTeams } = OPTIONS
    const wrapper = mount(TaskFilterBar, { props: { modelValue: emptyTaskFilters(), options: withoutTeams } })

    for (const group of ['project', 'type', 'assignee', 'status']) {
      expect(wrapper.find(`[data-testid="task-filter-group-${group}"]`).exists(), group).toBe(true)
    }
    expect(wrapper.find('[data-testid="task-filter-group-team"]').exists()).toBe(false)
  })
})

describe('TaskFilterBar (TASK 103)', () => {
  it('offers the five filters project, type, assignee, team and status', () => {
    const wrapper = mountBar()

    for (const group of ['project', 'type', 'assignee', 'team', 'status']) {
      expect(wrapper.find(`[data-testid="task-filter-group-${group}"]`).exists(), group).toBe(true)
    }
  })

  it('offers one checkbox per choice, labelled by its name', () => {
    const wrapper = mountBar()

    const expected: Array<[string, string]> = [
      ['task-filter-project-30', 'Kanbai'],
      ['task-filter-project-31', 'Website'],
      ['task-filter-type-50', 'Feature'],
      ['task-filter-type-51', 'Bug'],
      ['task-filter-assignee-7', 'Alice Martin'],
      ['task-filter-assignee-8', 'Carol Durand'],
      ['task-filter-team-1', 'Équipe Alpha'],
      ['task-filter-team-2', 'Équipe Beta'],
      ['task-filter-status-todo', 'To do'],
      ['task-filter-status-in_progress', 'In progress'],
      ['task-filter-status-done', 'Done'],
    ]
    for (const [testId, label] of expected) {
      const input = box(wrapper, testId)
      expect((input.element as HTMLInputElement).type, testId).toBe('checkbox')
      expect(input.element.closest('label')?.textContent ?? '', testId).toContain(label)
    }
  })

  it('checks the boxes of the values in the filters', () => {
    const wrapper = mountBar({ ...emptyTaskFilters(), projectIds: [31], statuses: ['done'] })

    expect((box(wrapper, 'task-filter-project-31').element as HTMLInputElement).checked).toBe(true)
    expect((box(wrapper, 'task-filter-project-30').element as HTMLInputElement).checked).toBe(false)
    expect((box(wrapper, 'task-filter-status-done').element as HTMLInputElement).checked).toBe(true)
    expect((box(wrapper, 'task-filter-status-todo').element as HTMLInputElement).checked).toBe(false)
  })

  it('emits the filters with the value added when a box is checked', async () => {
    const wrapper = mountBar()

    const next = await toggle(wrapper, 'task-filter-type-51')

    expect(next).toEqual({ ...emptyTaskFilters(), typeIds: [51] })
  })

  it('accepts several values for one filter, in the order selected', async () => {
    const wrapper = mountBar()

    await toggle(wrapper, 'task-filter-assignee-8')
    const next = await toggle(wrapper, 'task-filter-assignee-7')

    expect(next.assigneeIds).toEqual([8, 7])
    expect((box(wrapper, 'task-filter-assignee-7').element as HTMLInputElement).checked).toBe(true)
    expect((box(wrapper, 'task-filter-assignee-8').element as HTMLInputElement).checked).toBe(true)
  })

  it('combines the filters', async () => {
    const wrapper = mountBar()

    await toggle(wrapper, 'task-filter-project-30')
    await toggle(wrapper, 'task-filter-type-50')
    await toggle(wrapper, 'task-filter-assignee-7')
    await toggle(wrapper, 'task-filter-team-2')
    const next = await toggle(wrapper, 'task-filter-status-in_progress')

    expect(next).toEqual({
      projectIds: [30],
      typeIds: [50],
      assigneeIds: [7],
      teamIds: [2],
      statuses: ['in_progress'],
    })
  })

  it('emits the filters with the value removed when a checked box is unchecked', async () => {
    const wrapper = mountBar({ ...emptyTaskFilters(), statuses: ['todo', 'done'] })

    const next = await toggle(wrapper, 'task-filter-status-todo')

    expect(next.statuses).toEqual(['done'])
  })

  it('never mutates the filters it received', async () => {
    const filters = { ...emptyTaskFilters(), teamIds: [1] }
    const wrapper = mountBar(filters)

    await box(wrapper, 'task-filter-team-2').trigger('click')

    expect(filters.teamIds).toEqual([1])
    expect(emitted(wrapper).at(-1)?.teamIds).toEqual([1, 2])
  })

  it('resets every filter at once', async () => {
    const wrapper = mountBar({ ...emptyTaskFilters(), projectIds: [30], statuses: ['done'], teamIds: [2] })

    await box(wrapper, 'task-filter-reset').trigger('click')

    expect(emitted(wrapper).at(-1)).toEqual(emptyTaskFilters())
  })

  it('disables the reset when no filter is active', () => {
    const wrapper = mountBar()

    expect(box(wrapper, 'task-filter-reset').attributes('disabled')).toBeDefined()
  })
})

describe('TaskFilterBar as compact drop-downs', () => {
  it('names the single selected value on the drop-down button', () => {
    const wrapper = mountBar({ ...emptyTaskFilters(), assigneeIds: [8], statuses: ['done'] })

    expect(box(wrapper, 'task-filter-toggle-assignee').text()).toContain('Assigné : Carol Durand')
    expect(box(wrapper, 'task-filter-toggle-status').text()).toContain('Statut : Done')
    expect(box(wrapper, 'task-filter-toggle-project').text().trim()).toBe('Projet')
  })

  it('counts the selected values when there are several', () => {
    const wrapper = mountBar({ ...emptyTaskFilters(), projectIds: [30, 31] })

    expect(box(wrapper, 'task-filter-toggle-project').get('.task-filter-count').text()).toBe('2')
  })

  it('keeps a single drop-down open at a time and closes it on a click outside', () => {
    const wrapper = mount(TaskFilterBar, { props: { modelValue: emptyTaskFilters(), options: OPTIONS }, attachTo: document.body })
    const details = (testId: string) => box(wrapper, testId).element.parentElement as HTMLDetailsElement
    const open = (testId: string) => {
      details(testId).open = true
      details(testId).dispatchEvent(new Event('toggle'))
    }

    open('task-filter-toggle-project')
    open('task-filter-toggle-type')

    expect(details('task-filter-toggle-project').open).toBe(false)
    expect(details('task-filter-toggle-type').open).toBe(true)

    document.body.dispatchEvent(new Event('pointerdown', { bubbles: true }))
    expect(details('task-filter-toggle-type').open).toBe(false)
    wrapper.unmount()
  })
})

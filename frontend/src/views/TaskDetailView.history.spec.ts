import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend } from '../testing/fakeAccountBackend'
import { ALICE, CAROL, installTaskBackend, taskDetail } from '../testing/fakeTaskBackend'
import { closingComment } from '../testing/fakeClosedSprintBackend'

/**
 * TASK 102: the task detail page (/tasks/:id, TASK 106) exposes the history of the task
 * (GET /api/tasks/{id}/history, TaskHistory component inside TaskDetail):
 * - one entry `task-history-sprint-<sprintId>` per sprint the task took part in, in the API order,
 *   with the sprint name and the data of THAT participation (history-status-start/-end,
 *   history-initial, history-revised, history-not-planned, history-active for the running
 *   sprint), its closing comment (history-closing-comment-<sprintId>) and the blockages of the
 *   participation (history-sprint-blockage-<sprintId>-<blockageId>);
 * - every blocking / unblocking cycle `task-history-blockage-<blockageId>` with its comment, who
 *   blocked and, once unblocked, `blockage-unblocked-<blockageId>` with who unblocked.
 * These tests guard what TaskDetailView already wires (regression coverage of the DoD).
 */

const mounted: VueWrapper[] = []

const occurrence = (id: number, overrides: Record<string, unknown> = {}) => ({
  id,
  addedAfterStart: false,
  addedAt: '2026-10-13T08:00:00.000+00:00',
  statusAtStart: 'todo',
  statusAtEnd: 'in_progress',
  plannedStoryPoints: 5,
  initialTotalStoryPoints: 5,
  expectedStatus: 'done',
  typeAtEntry: { id: 50, name: 'Feature' },
  doneStoryPoints: 2,
  revisedRemainingStoryPoints: 6,
  revisedTotalStoryPoints: 8,
  ...overrides,
})

const FIRST_BLOCKAGE = {
  id: 301,
  comment: 'Waiting for the API keys.',
  blockedAt: '2026-10-15T08:00:00.000+00:00',
  blockedBy: ALICE,
  unblockedAt: '2026-10-17T08:00:00.000+00:00',
  unblockedBy: CAROL,
}

const SECOND_BLOCKAGE = {
  id: 302,
  comment: 'Server down.',
  blockedAt: '2026-11-03T08:00:00.000+00:00',
  blockedBy: CAROL,
  unblockedAt: null,
  unblockedBy: null,
}

const HISTORY = {
  task: { id: 7, title: 'Long task' },
  archive: null,
  sprints: [
    {
      sprint: {
        id: 11,
        number: 11,
        name: 'Sprint 11 - Core',
        team: { id: 1, name: 'Équipe Alpha', archived: false },
        startedAt: '2026-10-13T08:00:00.000+00:00',
        endedAt: '2026-10-27T08:00:00.000+00:00',
      },
      occurrence: occurrence(110),
      closingComment: closingComment(900, 'Carried over to the next sprint.'),
      blockages: [FIRST_BLOCKAGE],
    },
    {
      sprint: {
        id: 12,
        number: 12,
        name: 'Sprint 12 - Release',
        team: { id: 1, name: 'Équipe Alpha', archived: false },
        startedAt: '2026-10-27T08:00:00.000+00:00',
        endedAt: null,
      },
      occurrence: occurrence(120, {
        addedAfterStart: true,
        statusAtStart: null,
        statusAtEnd: null,
        plannedStoryPoints: null,
        initialTotalStoryPoints: 8,
        doneStoryPoints: null,
        revisedRemainingStoryPoints: null,
        revisedTotalStoryPoints: null,
      }),
      closingComment: null,
      blockages: [SECOND_BLOCKAGE],
    },
  ],
  blockages: [FIRST_BLOCKAGE, SECOND_BLOCKAGE],
}

async function openTask(): Promise<VueWrapper> {
  installAccountBackend()
  installTaskBackend({ details: { 7: taskDetail(7, { title: 'Long task', status: 'in_progress', blocked: true }) }, histories: { 7: HISTORY } })
  const { wrapper } = await mountApp('/tasks/7')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

describe('task detail: history of sprints and blockages (TASK 102)', () => {
  beforeEach(() => {
    localStorage.clear()
  })

  afterEach(() => {
    mounted.splice(0).forEach((wrapper) => wrapper.unmount())
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('lists the sprints the task took part in, with the data of each participation', async () => {
    const wrapper = await openTask()

    const history = wrapper.get('[data-testid="view-task-detail"] [data-testid="task-history"]')
    expect(history.findAll('[data-testid^="task-history-sprint-"]').map((entry) => entry.attributes('data-testid'))).toEqual([
      'task-history-sprint-11',
      'task-history-sprint-12',
    ])

    const closed = history.get('[data-testid="task-history-sprint-11"]')
    expect(closed.text()).toContain('Sprint 11 - Core')
    expect(closed.get('[data-testid="history-status-start-11"]').text()).toContain('To do')
    expect(closed.get('[data-testid="history-status-end-11"]').text()).toContain('In progress')
    expect(closed.get('[data-testid="history-initial-11"]').text()).toContain('5')
    expect(closed.get('[data-testid="history-revised-11"]').text()).toContain('8')
    expect(closed.get('[data-testid="history-closing-comment-11"]').text()).toContain('Carried over to the next sprint.')
    expect(closed.find('[data-testid="history-active-11"]').exists()).toBe(false)

    const running = history.get('[data-testid="task-history-sprint-12"]')
    expect(running.text()).toContain('Sprint 12 - Release')
    expect(running.find('[data-testid="history-active-12"]').exists()).toBe(true)
    expect(running.find('[data-testid="history-not-planned-12"]').exists()).toBe(true)
    expect(running.get('[data-testid="history-initial-12"]').text()).toContain('8')
    expect(running.find('[data-testid="history-closing-comment-12"]').exists()).toBe(false)
  })

  it('shows the blocking and unblocking cycles, globally and per participation', async () => {
    const wrapper = await openTask()

    const history = wrapper.get('[data-testid="task-history"]')
    expect(history.get('[data-testid="history-sprint-blockage-11-301"]').text()).toContain('Waiting for the API keys.')
    expect(history.get('[data-testid="history-sprint-blockage-12-302"]').text()).toContain('Server down.')

    const first = history.get('[data-testid="task-history-blockage-301"]')
    expect(first.text()).toContain('Waiting for the API keys.')
    expect(first.text()).toContain('Alice')
    expect(first.get('[data-testid="blockage-unblocked-301"]').text()).toContain('Carol')

    const second = history.get('[data-testid="task-history-blockage-302"]')
    expect(second.text()).toContain('Server down.')
    expect(second.text()).toContain('Carol')
    expect(second.find('[data-testid="blockage-unblocked-302"]').exists()).toBe(false)
  })
})

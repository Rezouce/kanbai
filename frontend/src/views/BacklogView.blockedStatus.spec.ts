import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { nextTick } from 'vue'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, type FakeTeam } from '../testing/fakeAccountBackend'
import { backlogTask } from '../testing/fakeTaskCreationBackend'
import { installBacklogBackend } from '../testing/fakeBacklogBackend'

/**
 * TASK 170 (TASK 041: « Le blocage remplace visuellement le statut actuel »): in the backlog, a
 * blocked task shows « Blocked » INSTEAD of its status, like the task detail. DOM contract of a
 * row (`backlog-task`, data-task-id): `backlog-task-status` (the status label) only when the task
 * is not blocked; `backlog-task-blocked` (« Blocked ») only when it is blocked.
 */

const ALPHA: FakeTeam = { id: 1, name: 'Équipe Alpha', archived: false }

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.unstubAllGlobals()
})

function row(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="view-backlog"] [data-testid="backlog-task"][data-task-id="${id}"]`) as DOMWrapper<Element>
}

describe('TASK 170: the blocking replaces the status in the backlog', () => {
  it('shows only « Blocked » for a blocked task, and the status otherwise', async () => {
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    installBacklogBackend({
      teams: [ALPHA],
      backlogs: {
        [ALPHA.id]: [
          backlogTask(101, ALPHA, { title: 'Blocked todo', backlogPosition: 0, status: 'todo', blocked: true }),
          backlogTask(102, ALPHA, { title: 'Blocked running', backlogPosition: 1, status: 'in_progress', blocked: true }),
          backlogTask(103, ALPHA, { title: 'Free running', backlogPosition: 2, status: 'in_progress', blocked: false }),
        ],
      },
    })
    const { wrapper } = await mountApp('/backlog')
    mounted.push(wrapper)
    await flushPromises()
    await nextTick()
    await flushPromises()

    for (const id of [101, 102]) {
      const blockedRow = row(wrapper, id)
      expect(blockedRow.find('[data-testid="backlog-task-status"]').exists(), `row ${id}`).toBe(false)
      expect(blockedRow.get('[data-testid="backlog-task-blocked"]').text().trim()).toBe('Bloquée')
      expect(blockedRow.text()).not.toContain('To do')
      expect(blockedRow.text()).not.toContain('In progress')
    }

    const free = row(wrapper, 103)
    expect(free.get('[data-testid="backlog-task-status"]').text().trim()).toBe('In progress')
    expect(free.find('[data-testid="backlog-task-blocked"]').exists()).toBe(false)
  })
})

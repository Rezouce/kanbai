import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, statusRefusalMessages, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend } from '../testing/fakeBlockingBackend'

/**
 * TASK 186 (3): a status change refused from the menu of a Kanban card reloads the board (the
 * refusal may come from a stale board, e.g. a status changed meanwhile by another user); the API
 * message stays in the `kanban-card-error` of the card.
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

type Json = Record<string, unknown>

function task(id: number, title: string, status: string): Json {
  return taskDetail(id, {
    title,
    team: ALPHA,
    status,
    blocked: false,
    assignees: status === 'todo' ? [] : [CAROL],
    backlogPosition: id,
    actions: noActions({ ...blockingActions(status, false, true) }),
  })
}

const mounted: VueWrapper[] = []

afterEach(() => {
  while (mounted.length > 0) mounted.pop()!.unmount()
  vi.unstubAllGlobals()
  window.history.replaceState(null, '', '/')
})

function card(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`) as DOMWrapper<Element>
}

function cardIdsOf(wrapper: VueWrapper, status: string): number[] {
  return wrapper
    .get(`[data-testid="kanban-column"][data-status="${status}"]`)
    .findAll('[data-testid="kanban-card"]')
    .map((c) => Number(c.attributes('data-task-id')))
}

describe('Kanban: a refused status change reloads the board (TASK 186)', () => {
  it('shows the card where the server has it, with the refusal message', async () => {
    const tasks = [task(7, 'Todo work', 'todo'), task(8, 'Running work', 'in_progress')]
    installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
    const taskBackend = installTaskBackend({
      details: Object.fromEntries(tasks.map((t) => [t.id as number, t])),
      activeSprintTaskIds: tasks.map((t) => t.id as number),
    })
    installBlockingBackend(taskBackend.backend)
    installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: tasks } } })
    taskBackend.backend.statusRefusals[8] = { status: 409, error: statusRefusalMessages.blocked('Running work') }
    const { wrapper } = await mountApp('/kanban')
    mounted.push(wrapper)
    await flushPromises()
    expect(cardIdsOf(wrapper, 'in_progress')).toEqual([8])

    await card(wrapper, 8).get('[data-testid="kanban-card-menu-button"]').trigger('click')
    await flushPromises()
    // Meanwhile another user moved the task to Done: the board shown is stale.
    tasks[1].status = 'done'
    await card(wrapper, 8).get('[data-testid="kanban-menu-status-todo"]').trigger('click')
    await flushPromises()

    expect(cardIdsOf(wrapper, 'in_progress')).toEqual([])
    expect(cardIdsOf(wrapper, 'done')).toEqual([8])
    expect(card(wrapper, 8).get('[data-testid="kanban-card-error"]').text()).toContain(statusRefusalMessages.blocked('Running work'))
  })
})

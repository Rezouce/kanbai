import { afterEach, describe, expect, it, vi } from 'vitest'
import { flushPromises, type DOMWrapper, type VueWrapper } from '@vue/test-utils'
import { mountApp } from '../testing/mountApp'
import { installAccountBackend, ALPHA } from '../testing/fakeAccountBackend'
import { installKanbanBackend } from '../testing/fakeKanbanBackend'
import { CAROL, installTaskBackend, noActions, statusRefusalMessages, taskDetail } from '../testing/fakeTaskBackend'
import { blockingActions, installBlockingBackend } from '../testing/fakeBlockingBackend'

/**
 * TASK 170: status transitions and unblocking from the menu of a Kanban card (TASK 040 / 042),
 * without drag and drop (DoD 039).
 *
 * The actions come from the server: opening the menu of a card loads GET /api/tasks/{id} and the
 * menu offers what its `actions` allow (no request other than this GET until an item is chosen).
 *
 * DOM contract, inside the `kanban-card-menu` of a card (on top of KanbanView.contextMenu.spec.ts):
 * - one item `kanban-menu-status-<target>` (role="menuitem") per target of
 *   `actions.statusTargets`; choosing it sends ONE PUT /api/tasks/{id}/status {"status": target},
 *   then the board is reloaded (the card moves to its new column); a refusal shows the API
 *   message in `kanban-card-error` (role="alert") inside the card;
 * - `kanban-menu-unblock` (« Débloquer », role="menuitem") when `actions.unblock` is true only;
 *   it opens, inside the card, the same unblocking dialog as the task detail (UnblockTaskAction:
 *   `unblock-dialog` with `unblock-choice-self`, `unblock-choice-replace_first` and
 *   `unblock-cancel` when the current developer is not assigned); a successful unblocking reloads
 *   the board.
 */

const SPRINT = { id: 12, number: 3, name: 'Sprint 3', startedAt: '2026-10-20T08:00:00.000+00:00' }

type Json = Record<string, unknown>

function task(id: number, title: string, status: string, blocked = false, actions: Json = {}): Json {
  return taskDetail(id, {
    title,
    team: ALPHA,
    status,
    blocked,
    assignees: status === 'todo' ? [] : [CAROL],
    backlogPosition: id,
    actions: noActions({ ...blockingActions(status, blocked, true), ...actions }),
  })
}

function setup(tasks: Json[] = [task(7, 'Todo work', 'todo'), task(8, 'Running work', 'in_progress'), task(9, 'Finished work', 'done'), task(10, 'Blocked work', 'in_progress', true)]) {
  installAccountBackend({ selectedTeamId: ALPHA.id, teams: [ALPHA] })
  const taskBackend = installTaskBackend({
    details: Object.fromEntries(tasks.map((t) => [t.id as number, t])),
    activeSprintTaskIds: tasks.map((t) => t.id as number),
  })
  const blocking = installBlockingBackend(taskBackend.backend)
  // Same objects as the details: a change is visible on the board at its next load.
  const kanban = installKanbanBackend({ boards: { [ALPHA.id]: { team: ALPHA, sprint: SPRINT, items: tasks } } })
  return { blocking, kanban, taskBackend }
}

const mounted: VueWrapper[] = []

async function open() {
  const { wrapper } = await mountApp('/kanban')
  mounted.push(wrapper)
  await flushPromises()
  return wrapper
}

function card(wrapper: VueWrapper, id: number): DOMWrapper<Element> {
  return wrapper.get(`[data-testid="kanban-card"][data-task-id="${id}"]`) as DOMWrapper<Element>
}

function menuOf(wrapper: VueWrapper, id: number) {
  return card(wrapper, id).find('[data-testid="kanban-card-menu"]')
}

async function openMenu(wrapper: VueWrapper, id: number): Promise<void> {
  await card(wrapper, id).get('[data-testid="kanban-card-menu-button"]').trigger('click')
  await flushPromises()
}

function statusItems(wrapper: VueWrapper, id: number): string[] {
  return menuOf(wrapper, id)
    .findAll('[data-testid^="kanban-menu-status-"]')
    .map((item) => item.attributes('data-testid')!.replace('kanban-menu-status-', ''))
    .sort()
}

function cardIdsOf(wrapper: VueWrapper, status: string): number[] {
  return wrapper
    .get(`[data-testid="kanban-column"][data-status="${status}"]`)
    .findAll('[data-testid="kanban-card"]')
    .map((c) => Number(c.attributes('data-task-id')))
}

describe('Kanban: status transitions and unblocking from the card menu (TASK 170)', () => {
  afterEach(() => {
    while (mounted.length > 0) mounted.pop()!.unmount()
    vi.unstubAllGlobals()
    window.history.replaceState(null, '', '/')
  })

  it('offers the transitions allowed by the server, as menu items', async () => {
    setup()
    const wrapper = await open()

    for (const [id, expected] of [
      [7, ['in_progress']],
      [8, ['done', 'todo']],
      [9, ['in_progress', 'todo']],
      [10, []],
    ] as const) {
      await openMenu(wrapper, id)
      expect(statusItems(wrapper, id), `card ${id}`).toEqual(expected)
      for (const item of menuOf(wrapper, id).findAll('button')) {
        expect(item.attributes('role')).toBe('menuitem')
      }
    }
  })

  it('follows the server actions rather than the card status', async () => {
    // E.g. a Done task of a closed sprint is frozen: the server offers no transition.
    setup([task(9, 'Frozen work', 'done', false, { statusTargets: [] })])
    const wrapper = await open()

    await openMenu(wrapper, 9)

    expect(statusItems(wrapper, 9)).toEqual([])
  })

  it('moves a To do task to In progress: PUT /api/tasks/{id}/status, then the card changes column', async () => {
    const { taskBackend } = setup()
    const wrapper = await open()
    expect(cardIdsOf(wrapper, 'todo')).toEqual([7])

    await openMenu(wrapper, 7)
    await menuOf(wrapper, 7).get('[data-testid="kanban-menu-status-in_progress"]').trigger('click')
    await flushPromises()

    const writes = taskBackend.calls.filter((call: { method: string }) => call.method !== 'GET')
    expect(writes.map((call: { method: string; url: string }) => [call.method, call.url])).toEqual([['PUT', '/api/tasks/7/status']])
    expect(writes.map((call: { body?: unknown }) => call.body)).toEqual([{ status: 'in_progress' }])
    expect(cardIdsOf(wrapper, 'todo')).toEqual([])
    expect(cardIdsOf(wrapper, 'in_progress')).toEqual([7, 8, 10])
    expect(menuOf(wrapper, 7).exists()).toBe(false)
  })

  it('shows the refusal of the server in the card and leaves it in its column', async () => {
    const { taskBackend } = setup()
    taskBackend.backend.statusRefusals[8] = { status: 409, error: statusRefusalMessages.blocked('Running work') }
    const wrapper = await open()

    await openMenu(wrapper, 8)
    await menuOf(wrapper, 8).get('[data-testid="kanban-menu-status-done"]').trigger('click')
    await flushPromises()

    const error = card(wrapper, 8).get('[data-testid="kanban-card-error"]')
    expect(error.attributes('role')).toBe('alert')
    expect(error.text()).toContain(statusRefusalMessages.blocked('Running work'))
    expect(cardIdsOf(wrapper, 'in_progress')).toEqual([8, 10])
  })

  it('offers « Débloquer » only when the server allows the unblocking', async () => {
    setup([
      task(7, 'Todo work', 'todo'),
      task(10, 'Blocked work', 'in_progress', true),
      // Archived blocked task: the server refuses the unblocking (TASK 147).
      task(11, 'Archived blocked work', 'in_progress', true, { unblock: false }),
    ])
    const wrapper = await open()

    for (const [id, unblockable] of [
      [7, false],
      [10, true],
      [11, false],
    ] as const) {
      await openMenu(wrapper, id)
      const item = menuOf(wrapper, id).find('[data-testid="kanban-menu-unblock"]')
      expect(item.exists(), `card ${id}`).toBe(unblockable)
      if (unblockable) {
        expect(item.attributes('role')).toBe('menuitem')
        expect(item.text()).toBe('Débloquer')
      }
    }
  })

  it('« Débloquer » opens the three-option unblocking dialog, without any request', async () => {
    const { blocking } = setup()
    const wrapper = await open()

    await openMenu(wrapper, 10)
    await menuOf(wrapper, 10).get('[data-testid="kanban-menu-unblock"]').trigger('click')
    await flushPromises()

    const dialog = card(wrapper, 10).get('[data-testid="unblock-dialog"]')
    expect(dialog.attributes('role')).toBe('dialog')
    expect(dialog.find('[data-testid="unblock-choice-self"]').exists()).toBe(true)
    expect(dialog.find('[data-testid="unblock-choice-replace_first"]').exists()).toBe(true)
    expect(dialog.find('[data-testid="unblock-cancel"]').exists()).toBe(true)
    expect(blocking.calls).toEqual([])

    await dialog.get('[data-testid="unblock-cancel"]').trigger('click')
    await flushPromises()
    expect(card(wrapper, 10).find('[data-testid="unblock-dialog"]').exists()).toBe(false)
    expect(blocking.calls).toEqual([])
    expect(card(wrapper, 10).find('[data-testid="kanban-card-blocked"]').exists()).toBe(true)
  })

  it('names the task in the consequences of the unblocking (TASK 189)', async () => {
    setup()
    const wrapper = await open()

    await openMenu(wrapper, 10)
    await menuOf(wrapper, 10).get('[data-testid="kanban-menu-unblock"]').trigger('click')
    await flushPromises()

    const consequences = card(wrapper, 10).get('[data-testid="unblock-consequences"]').text()
    expect(consequences).toContain('La tâche « Blocked work » sera débloquée.')
    expect(consequences).not.toContain('cette tâche')
  })

  it('unblocks from the dialog, then reloads the board', async () => {
    const { blocking } = setup()
    const wrapper = await open()

    await openMenu(wrapper, 10)
    await menuOf(wrapper, 10).get('[data-testid="kanban-menu-unblock"]').trigger('click')
    await flushPromises()
    await card(wrapper, 10).get('[data-testid="unblock-choice-self"]').trigger('click')
    await flushPromises()

    expect(blocking.calls.map((call: { method: string; url: string }) => [call.method, call.url])).toEqual([['POST', '/api/tasks/10/unblock']])
    expect(card(wrapper, 10).find('[data-testid="kanban-card-blocked"]').exists()).toBe(false)
    expect(card(wrapper, 10).find('[data-testid="unblock-dialog"]').exists()).toBe(false)
  })
})
